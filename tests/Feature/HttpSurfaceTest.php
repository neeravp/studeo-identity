<?php

declare(strict_types=1);

use Closure;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use Laravel\Passkeys\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Studeo\Identity\Events\UserDeleted;
use Studeo\Identity\Events\UserInvited;
use Studeo\Identity\Events\UserReinstated;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Events\UserSuspended;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserInvitationNotification;
use Studeo\Identity\Screens;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\Support\RouteTable;
use Studeo\Identity\Tests\Support\SoftwareAuthenticator;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @return array<string, mixed>
 */
function httpSurfaceConfig(bool $pages): array
{
    return [
        'fortify.features' => [
            Features::resetPasswords(),
            Features::registration(),
            Features::emailVerification(),
            Features::updateProfileInformation(),
            Features::updatePasswords(),
            Features::twoFactorAuthentication(),
            Features::passkeys(),
        ],
        'fortify.views' => $pages,
    ];
}

/**
 * The Fortify routes that only show a page. Identity has none: a frontend serves the pages.
 *
 * @return list<string>
 */
function httpSurfacePageRouteNames(): array
{
    return [
        'login',
        'password.confirm',
        'password.request',
        'password.reset',
        'register',
        'two-factor.login',
        'verification.notice',
    ];
}

/**
 * @return array<string, array{name: string, methods: list<string>, uri: string}>
 */
function httpSurfaceTable(string $source, bool $pages): array
{
    if ($source === 'fortify') {
        return RouteTable::byName(RouteTable::of(dirname(__DIR__, 2).'/vendor/laravel/fortify/routes/routes.php', httpSurfaceConfig($pages)));
    }

    return RouteTable::byName([
        ...RouteTable::of(dirname(__DIR__, 2).'/routes/identity.php', httpSurfaceConfig($pages)),
        ...RouteTable::of(dirname(__DIR__, 2).'/routes/api.php', httpSurfaceConfig($pages)),
    ]);
}

it('registers every route of the Fortify route file under the same name, method and path, except the routes that only show a page', function () {
    $fortify = httpSurfaceTable('fortify', true);
    $fortifyWithoutPages = httpSurfaceTable('fortify', false);
    $identity = httpSurfaceTable('identity', true);

    $pages = array_values(array_diff(array_keys($fortify), array_keys($fortifyWithoutPages)));
    sort($pages);
    $missing = array_values(array_diff(array_keys($fortify), array_keys($identity)));
    sort($missing);

    $differences = [];

    foreach ($fortify as $name => $route) {
        if (isset($identity[$name]) && $identity[$name] !== $route) {
            $differences[] = "{$name}: Fortify ".implode('|', $route['methods']).' '.$route['uri'].', Identity '.implode('|', $identity[$name]['methods']).' '.$identity[$name]['uri'];
        }
    }

    expect($fortify)->toHaveKeys(['login', 'login.store', 'two-factor.disable', 'passkey.destroy'])
        ->and($pages)->toBe(httpSurfacePageRouteNames())
        ->and($missing)->toBe(httpSurfacePageRouteNames())
        ->and($differences)->toBe([]);
});

it('names every route that Fortify does not have with the identity prefix', function () {
    $fortify = httpSurfaceTable('fortify', true);
    $identity = httpSurfaceTable('identity', true);

    $own = array_values(array_diff(array_keys($identity), array_keys($fortify)));
    $unprefixed = array_values(array_filter($own, fn (string $name): bool => ! str_starts_with($name, 'identity.')));

    expect($own)->not->toBeEmpty()
        ->and($unprefixed)->toBe([]);
});

it('registers the same routes whether Fortify is told to show its pages or not', function () {
    $withPages = httpSurfaceTable('identity', true);

    expect($withPages)->not->toBeEmpty()
        ->and(httpSurfaceTable('identity', false))->toBe($withPages);
});

// Registers the two pages a host serves and lifts the limits, so that the throttle never answers before the middleware under test.
function httpSurfacePages(): void
{
    app('router')->get('/login', fn (): string => '')->name('login');
    app('router')->get('/user/confirm-password', fn (): string => '')->name('password.confirm');
    app('router')->getRoutes()->refreshNameLookups();

    foreach (array_keys((array) config('identity.rate_limits')) as $limiter) {
        config()->set("identity.rate_limits.{$limiter}.attempts", 1000);
    }
}

/**
 * @return list<Route>
 */
function httpSurfaceIdentityRoutes(): array
{
    return array_values(array_filter(
        app('router')->getRoutes()->getRoutes(),
        fn (Route $route): bool => str_starts_with((string) $route->getName(), 'identity.'),
    ));
}

function httpSurfaceUri(Route $route): string
{
    return '/'.ltrim(str_replace(['{user}', '{role}', '{change}'], ['1', 'editor', '1'], $route->uri()), '/');
}

function httpSurfaceHasMiddleware(Route $route, string $prefix): bool
{
    foreach ($route->gatherMiddleware() as $middleware) {
        if (is_string($middleware) && str_starts_with($middleware, $prefix)) {
            return true;
        }
    }

    return false;
}

/**
 * What each Identity route requires besides a signed-in user: the administrator middleware (`identity.owner` for a route under the owner path, `identity.admin` for the others) and a recent password confirmation.
 *
 * @return array<string, array{administrator: bool, confirmation: bool}>
 */
function httpSurfaceProtection(): array
{
    return [
        'identity.passkeys.index' => ['administrator' => false, 'confirmation' => false],
        'identity.profile.show' => ['administrator' => false, 'confirmation' => false],
        'identity.profile.update' => ['administrator' => false, 'confirmation' => false],
        'identity.profile.avatar.update' => ['administrator' => false, 'confirmation' => false],
        'identity.profile.avatar.destroy' => ['administrator' => false, 'confirmation' => false],
        'identity.username.update' => ['administrator' => false, 'confirmation' => true],
        'identity.sessions.index' => ['administrator' => false, 'confirmation' => false],
        'identity.sessions.destroy-others' => ['administrator' => false, 'confirmation' => true],
        'identity.account.destroy' => ['administrator' => false, 'confirmation' => true],
        'identity.email-change.confirm' => ['administrator' => false, 'confirmation' => false],
        'identity.email-change.cancel' => ['administrator' => false, 'confirmation' => false],
        'identity.email-change.destroy' => ['administrator' => false, 'confirmation' => true],
        'identity.admin.users.store' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.users.invitation.resend' => ['administrator' => true, 'confirmation' => true],
        'identity.owner.handover' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.users.suspend' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.users.reinstate' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.users.destroy' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.users.email.update' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.users.email-changes.index' => ['administrator' => true, 'confirmation' => false],
        'identity.admin.users.index' => ['administrator' => true, 'confirmation' => false],
        'identity.admin.users.show' => ['administrator' => true, 'confirmation' => false],
        'identity.admin.roles.index' => ['administrator' => true, 'confirmation' => false],
        'identity.admin.roles.show' => ['administrator' => true, 'confirmation' => false],
        'identity.admin.abilities.index' => ['administrator' => true, 'confirmation' => false],
        'identity.admin.roles.store' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.roles.update' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.roles.destroy' => ['administrator' => true, 'confirmation' => true],
        'identity.admin.roles.abilities.sync' => ['administrator' => true, 'confirmation' => true],
        'identity.users.roles.assign' => ['administrator' => false, 'confirmation' => true],
        'identity.users.roles.revoke' => ['administrator' => false, 'confirmation' => true],
        'identity.assignable-roles.index' => ['administrator' => false, 'confirmation' => false],
    ];
}

function httpSurfaceRequires(Route $route, string $requirement): bool
{
    return httpSurfaceProtection()[(string) $route->getName()][$requirement] ?? false;
}

function httpSurfaceAdministrator(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $administrator */
    $administrator = HostUser::factory()->create();
    $role->users()->attach($administrator->getKey());

    return $administrator;
}

/**
 * @return TestResponse<Response>
 */
function httpSurfaceAnswer(TestCase $test, Route $route, bool $json): TestResponse
{
    $method = $route->methods()[0];
    $uri = httpSurfaceUri($route);

    return $json ? $test->json($method, $uri) : $test->call($method, $uri);
}

/**
 * @param  TestResponse<Response>  $response
 */
function httpSurfaceDifference(string $label, TestResponse $response, int $status, ?string $location): ?string
{
    $actualLocation = $response->headers->get('Location');

    if ($response->getStatusCode() === $status && $actualLocation === $location) {
        return null;
    }

    return "{$label}: expected {$status}".($location === null ? '' : " to {$location}").', got '.$response->getStatusCode().($actualLocation === null ? '' : " to {$actualLocation}");
}

function httpSurfaceIsApi(Route $route): bool
{
    return str_starts_with($route->uri(), ApiPath::uri(''));
}

it('answers a guest on every Identity route that needs a signed-in user with 401, or with a redirect to the login page when JSON is not asked for and the route is not an API route', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $routes = array_values(array_filter(httpSurfaceIdentityRoutes(), fn (Route $route): bool => httpSurfaceHasMiddleware($route, 'auth')));
    $differences = [];

    foreach ($routes as $route) {
        $differences[] = httpSurfaceDifference("{$route->getName()} as JSON", httpSurfaceAnswer($this, $route, true), 401, null);
        $differences[] = httpSurfaceIsApi($route)
            ? httpSurfaceDifference("{$route->getName()} as a page", httpSurfaceAnswer($this, $route, false), 401, null)
            : httpSurfaceDifference("{$route->getName()} as a page", httpSurfaceAnswer($this, $route, false), 302, route('login'));
    }

    expect($routes)->not->toBeEmpty()
        ->and(array_values(array_filter($differences)))->toBe([]);
});

it('answers a request without a valid signature with 403 on every Identity route that needs no sign-in', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $routes = array_values(array_filter(httpSurfaceIdentityRoutes(), fn (Route $route): bool => ! httpSurfaceHasMiddleware($route, 'auth')));
    $differences = [];

    foreach ($routes as $route) {
        $differences[] = httpSurfaceDifference("{$route->getName()} as JSON", httpSurfaceAnswer($this, $route, true), 403, null);
        $differences[] = httpSurfaceDifference("{$route->getName()} as a page", httpSurfaceAnswer($this, $route, false), 403, null);
    }

    $names = array_map(fn (Route $route): string => (string) $route->getName(), $routes);

    expect($routes)->not->toBeEmpty()
        ->and($names)->toContain('identity.email-change.cancel')
        ->and(array_values(array_filter($differences)))->toBe([]);
});

it('answers a signed-in user who is not an administrator with 403 on every administrative route, whether JSON is asked for or not', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $routes = array_values(array_filter(httpSurfaceIdentityRoutes(), fn (Route $route): bool => httpSurfaceRequires($route, 'administrator')));
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $this->actingAs($user);
    $differences = [];

    foreach ($routes as $route) {
        $differences[] = httpSurfaceDifference("{$route->getName()} as JSON", httpSurfaceAnswer($this, $route, true), 403, null);
        $differences[] = httpSurfaceDifference("{$route->getName()} as a page", httpSurfaceAnswer($this, $route, false), 403, null);
    }

    expect($routes)->not->toBeEmpty()
        ->and(array_values(array_filter($differences)))->toBe([]);
});

it('answers an administrator without a password confirmation with 423, or with a redirect to the confirmation page when JSON is not asked for and the route is not an API route', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $routes = array_values(array_filter(httpSurfaceIdentityRoutes(), fn (Route $route): bool => httpSurfaceRequires($route, 'confirmation')));
    $this->actingAs(httpSurfaceAdministrator());
    $differences = [];

    foreach ($routes as $route) {
        $differences[] = httpSurfaceDifference("{$route->getName()} as JSON", httpSurfaceAnswer($this, $route, true), 423, null);
        $differences[] = httpSurfaceIsApi($route)
            ? httpSurfaceDifference("{$route->getName()} as a page", httpSurfaceAnswer($this, $route, false), 423, null)
            : httpSurfaceDifference("{$route->getName()} as a page", httpSurfaceAnswer($this, $route, false), 302, route('password.confirm'));
    }

    expect($routes)->not->toBeEmpty()
        ->and(array_values(array_filter($differences)))->toBe([]);
});

it('protects every Identity route with the administrator role and the password confirmation as the table says', function () {
    $routes = httpSurfaceIdentityRoutes();
    $names = array_map(fn (Route $route): string => (string) $route->getName(), $routes);
    $listed = array_keys(httpSurfaceProtection());
    sort($names);
    sort($listed);
    $differences = [];

    foreach ($routes as $route) {
        $wanted = httpSurfaceProtection()[(string) $route->getName()] ?? null;

        if ($wanted === null) {
            continue;
        }

        $guard = str_starts_with((string) $route->getName(), 'identity.owner.') ? 'identity.owner' : 'identity.admin';

        if (httpSurfaceHasMiddleware($route, $guard) !== $wanted['administrator']) {
            $differences[] = "{$route->getName()}: the administrator middleware does not match the table";
        }

        if (httpSurfaceHasMiddleware($route, httpSurfaceIsApi($route) ? 'identity.confirm' : 'password.confirm') !== $wanted['confirmation']) {
            $differences[] = "{$route->getName()}: the confirmation middleware does not match the table";
        }
    }

    expect($names)->toBe($listed)
        ->and($differences)->toBe([]);
});

it('answers input that fails validation with 422 and the errors as JSON, also when JSON is not asked for', function (string $routeName, string $field, bool $administrator) {
    /** @var TestCase $this */
    httpSurfacePages();
    $route = app('router')->getRoutes()->getByName($routeName) ?? throw new RuntimeException("Route [{$routeName}] is not registered.");
    /** @var HostUser $user */
    $user = $administrator ? httpSurfaceAdministrator() : HostUser::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    httpSurfaceAnswer($this, $route, true)->assertUnprocessable()->assertJsonValidationErrors([$field]);
    httpSurfaceAnswer($this, $route, false)->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'create an administrator user' => ['identity.admin.users.store', 'name', true],
    'hand over the administrator role' => ['identity.owner.handover', 'user', true],
    'create a role' => ['identity.admin.roles.store', 'name', true],
    'sync the abilities of a role' => ['identity.admin.roles.abilities.sync', 'abilities', true],
    'change the username' => ['identity.username.update', 'username', false],
]);

function httpSurfaceVerified(HostUser $user): HostUser
{
    $user->forceFill(['email_verified_at' => now()])->save();
    $user->refresh();

    return $user;
}

function httpSurfaceAbilities(): void
{
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
    app(AbilityRegistry::class)->register(['forum.topics.pin', 'forum.topics.move']);
}

it('hands the administrator role over and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    $administrator = httpSurfaceVerified(httpSurfaceAdministrator());
    /** @var HostUser $target */
    $target = HostUser::factory()->create();
    httpSurfaceVerified($target);

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('POST', ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()]);

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(Role::query()->where('slug', 'admin')->firstOrFail()->users()->whereKey($target->getKey())->exists())->toBeTrue();
});

it('creates a role and answers 201 with the role data when JSON is not asked for', function () {
    /** @var TestCase $this */
    $this->actingAs(httpSurfaceAdministrator())->withSession(['auth.password_confirmed_at' => time()]);

    $response = $this->call('POST', ApiPath::of('/identity/admin/roles'), ['name' => 'Reviewer', 'slug' => 'reviewer']);

    $response->assertCreated();
    expect($response->json('slug'))->toBe('reviewer')
        ->and($response->json('name'))->toBe('Reviewer')
        ->and(Role::query()->where('slug', 'reviewer')->exists())->toBeTrue();
});

it('updates a role and answers 200 with the role data when JSON is not asked for', function () {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $this->actingAs(httpSurfaceAdministrator())->withSession(['auth.password_confirmed_at' => time()]);

    $response = $this->call('PATCH', ApiPath::of('/identity/admin/roles/editor'), ['name' => 'Chief Editor']);

    $response->assertOk();
    expect($response->json('slug'))->toBe('editor')
        ->and($response->json('name'))->toBe('Chief Editor')
        ->and(Role::query()->where('slug', 'editor')->firstOrFail()->name)->toBe('Chief Editor');
});

it('deletes a role and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $this->actingAs(httpSurfaceAdministrator())->withSession(['auth.password_confirmed_at' => time()]);

    $response = $this->call('DELETE', ApiPath::of('/identity/admin/roles/editor'));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(Role::query()->where('slug', 'editor')->exists())->toBeFalse();
});

it('syncs the abilities of a role and answers 200 with the role data when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfaceAbilities();
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $this->actingAs(httpSurfaceAdministrator())->withSession(['auth.password_confirmed_at' => time()]);

    $response = $this->call('PUT', ApiPath::of('/identity/admin/roles/editor/abilities'), ['abilities' => ['forum.topics.pin']]);

    $response->assertOk();
    expect($response->json('slug'))->toBe('editor')
        ->and($response->json('abilities'))->toBe(['forum.topics.pin']);
});

it('lists the roles and answers 200 with the role data when JSON is not asked for', function () {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $this->actingAs(httpSurfaceAdministrator());

    $response = $this->call('GET', ApiPath::of('/identity/admin/roles'));

    $response->assertOk()->assertJsonFragment(['slug' => 'editor', 'name' => 'Editor']);
});

it('lists the users and answers 200 with the page when JSON is not asked for', function () {
    /** @var TestCase $this */
    $administrator = httpSurfaceAdministrator();
    $this->actingAs($administrator);

    $response = $this->call('GET', ApiPath::of('/identity/admin/users'));

    $response->assertOk()->assertJsonFragment(['id' => (string) $administrator->getKey()]);
    expect($response->json('meta.current_page'))->toBe(1);
});

it('shows a role and answers 200 with the role data when JSON is not asked for', function () {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $this->actingAs(httpSurfaceAdministrator());

    $response = $this->call('GET', ApiPath::of('/identity/admin/roles/editor'));

    $response->assertOk();
    expect($response->json('slug'))->toBe('editor')
        ->and($response->json('name'))->toBe('Editor');
});

it('lists the abilities and answers 200 with their names when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfaceAbilities();
    $this->actingAs(httpSurfaceAdministrator());

    $response = $this->call('GET', ApiPath::of('/identity/admin/abilities'));

    $response->assertOk();
    expect($response->json())->toContain('forum.topics.pin')
        ->and($response->json())->toContain('forum.topics.move');
});

function httpSurfaceUserWithProfile(string $username = 'janedoe'): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => $username]);

    return $user;
}

function httpSurfaceWithSessionTable(Closure $test): void
{
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $test();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
}

function httpSurfaceInsertSession(string $id, HostUser $user, int $lastActivity): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'HttpSurfaceTest',
        'payload' => 'payload-data',
        'last_activity' => $lastActivity,
    ]);
}

it('shows the account state and answers 200 when JSON is not asked for', function () {
    /** @var TestCase $this */
    $user = httpSurfaceUserWithProfile();

    $response = $this->actingAs($user)->call('GET', ApiPath::of('/identity/profile'));

    $response->assertOk();
    expect($response->json('username'))->toBe('janedoe')
        ->and($response->json('email'))->toBe($user->email);
});

it('updates the profile and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    $user = httpSurfaceUserWithProfile();

    $response = $this->actingAs($user)->call('PATCH', ApiPath::of('/identity/profile'), ['bio' => 'Updated bio', 'timezone' => 'Europe/London']);

    $response->assertNoContent();
    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($response->getContent())->toBe('')
        ->and($profile->bio)->toBe('Updated bio')
        ->and($profile->timezone)->toBe('Europe/London');
});

it('changes the username and answers 200 with the stored username when JSON is not asked for', function () {
    /** @var TestCase $this */
    $user = httpSurfaceUserWithProfile();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('PUT', ApiPath::of('/identity/username'), ['username' => 'janedoe_new']);

    $response->assertOk();
    expect($response->json('username'))->toBe('janedoe_new')
        ->and(UserProfile::query()->forUser($user)->firstOrFail()->username)->toBe('janedoe_new');
});

it('lists the sessions of the user newest first and answers 200 when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfaceWithSessionTable(function () {
        $user = httpSurfaceUserWithProfile();
        httpSurfaceInsertSession('session_alpha', $user, time() - 100);
        httpSurfaceInsertSession('session_beta', $user, time());

        $response = $this->actingAs($user)->call('GET', ApiPath::of('/identity/sessions'));

        $response->assertOk();
        /** @var list<array<string, mixed>> $data */
        $data = $response->json();
        expect($data)->toHaveCount(2)
            ->and($data[0]['id'])->toBe(hash('sha256', 'session_beta'))
            ->and($data[1]['id'])->toBe(hash('sha256', 'session_alpha'));
    });
});

it('ends the other sessions of the user and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfaceWithSessionTable(function () {
        $user = httpSurfaceUserWithProfile();
        $otherUser = httpSurfaceUserWithProfile('otherdoe');
        httpSurfaceInsertSession('session_user_1', $user, time());
        httpSurfaceInsertSession('session_user_2', $user, time());
        httpSurfaceInsertSession('session_other_user', $otherUser, time());

        $response = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->call('POST', ApiPath::of('/identity/sessions/logout-others'));

        $response->assertNoContent();
        expect($response->getContent())->toBe('')
            ->and(DB::table('sessions')->whereIn('id', ['session_user_1', 'session_user_2'])->count())->toBe(0)
            ->and(DB::table('sessions')->where('id', 'session_other_user')->exists())->toBeTrue();
    });
});

it('lists the passkeys of the user and answers 200 when JSON is not asked for', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $user->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'cred-laptop', 'credential' => ['key' => 'data']]);

    $response = $this->actingAs($user)->call('GET', ApiPath::of('/identity/passkeys'));

    $response->assertOk();
    /** @var list<array<string, mixed>> $data */
    $data = $response->json();
    expect($data)->toHaveCount(1)
        ->and($data[0]['name'])->toBe('Laptop')
        ->and(array_keys($data[0]))->toBe(['id', 'name', 'created_at', 'last_used_at']);
});

function httpSurfaceInvitations(): void
{
    app('router')->get('/reset-password/{token}', fn (): string => '')->name('password.reset');
    app('router')->getRoutes()->refreshNameLookups();
}

function httpSurfaceTarget(bool $suspended = false, bool $invited = false): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $key = $user->getKey();
    UserProfile::query()->create([
        'user_id' => $key,
        'username' => 'target_'.$key,
        'suspended_at' => $suspended ? now() : null,
        'invited_at' => $invited ? now() : null,
    ]);

    return $user;
}

it('invites a user and answers 201 with the data of the user when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfaceInvitations();
    Notification::fake();
    Event::fake([UserInvited::class]);
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $administrator = httpSurfaceAdministrator();

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('POST', ApiPath::of('/identity/admin/users'), [
            'name' => 'Invited User',
            'email' => 'invited@example.com',
            'roles' => ['editor'],
        ]);

    $response->assertCreated();
    expect($response->json('email'))->toBe('invited@example.com')
        ->and($response->json('name'))->toBe('Invited User')
        ->and($response->json('roles'))->toBe(['editor'])
        ->and(HostUser::query()->where('email', 'invited@example.com')->exists())->toBeTrue();
    Event::assertDispatched(UserInvited::class);
});

it('resends an invitation and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfaceInvitations();
    Notification::fake();
    Event::fake([UserInvited::class]);
    $administrator = httpSurfaceAdministrator();
    $target = httpSurfaceTarget(invited: true);

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('POST', ApiPath::of("/identity/admin/users/{$target->getKey()}/invitation"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('');
    Event::assertDispatched(UserInvited::class);
    Notification::assertSentTo($target, UserInvitationNotification::class);
});

it('suspends a user and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([UserSuspended::class]);
    $administrator = httpSurfaceAdministrator();
    $target = httpSurfaceTarget();

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('POST', ApiPath::of("/identity/admin/users/{$target->getKey()}/suspension"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(UserProfile::query()->forUser($target)->firstOrFail()->isSuspended())->toBeTrue();
    Event::assertDispatched(UserSuspended::class);
});

it('reinstates a user and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([UserReinstated::class]);
    $administrator = httpSurfaceAdministrator();
    $target = httpSurfaceTarget(suspended: true);

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('POST', ApiPath::of("/identity/admin/users/{$target->getKey()}/reinstatement"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(UserProfile::query()->forUser($target)->firstOrFail()->isSuspended())->toBeFalse();
    Event::assertDispatched(UserReinstated::class);
});

it('deletes a user and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([UserDeleted::class]);
    $administrator = httpSurfaceAdministrator();
    $target = httpSurfaceTarget();
    $key = $target->getKey();

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('DELETE', ApiPath::of("/identity/admin/users/{$key}"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(HostUser::query()->whereKey($key)->exists())->toBeFalse();
    Event::assertDispatched(UserDeleted::class);
});

it('assigns a role to a user and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    Event::fake([UserRoleAssigned::class]);
    $administrator = httpSurfaceAdministrator();
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    /** @var HostUser $target */
    $target = HostUser::factory()->create();

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('PUT', ApiPath::of("/identity/users/{$target->getKey()}/roles/editor"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(Role::query()->where('slug', 'editor')->firstOrFail()->users()->whereKey($target->getKey())->exists())->toBeTrue();
    Event::assertDispatched(UserRoleAssigned::class);
});

it('revokes a role from a user and answers 204 with an empty body when JSON is not asked for', function () {
    /** @var TestCase $this */
    Event::fake([UserRoleRevoked::class]);
    $administrator = httpSurfaceAdministrator();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    /** @var HostUser $target */
    $target = HostUser::factory()->create();
    $role->users()->attach($target->getKey());

    $response = $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('DELETE', ApiPath::of("/identity/users/{$target->getKey()}/roles/editor"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(Role::query()->where('slug', 'editor')->firstOrFail()->users()->whereKey($target->getKey())->exists())->toBeFalse();
    Event::assertDispatched(UserRoleRevoked::class);
});

it('lists the roles an administrator may assign and answers 200 when JSON is not asked for', function () {
    /** @var TestCase $this */
    $administrator = httpSurfaceAdministrator();
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    $response = $this->actingAs($administrator)->call('GET', ApiPath::of('/identity/assignable-roles'));

    $response->assertOk();
    /** @var list<array<string, mixed>> $data */
    $data = $response->json();
    expect(array_column($data, 'slug'))->toContain('editor');
});

it('signs a user in and redirects to the home page when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);

    $response = $this->call('POST', '/login', ['login_identifier' => $user->email, 'password' => 'ValidPassword123']);

    $response->assertRedirect('/home');
    $this->assertAuthenticatedAs($user);
});

it('redirects to the two-factor challenge and does not sign the user in when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    app('router')->get('/two-factor-stub', fn (): string => '')->name('two-factor.login');
    app('router')->getRoutes()->refreshNameLookups();

    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'password' => Hash::make('ValidPassword123'),
        'two_factor_secret' => 'encrypted-secret',
        'two_factor_confirmed_at' => now(),
    ]);

    $response = $this->call('POST', '/login', ['login_identifier' => $user->email, 'password' => 'ValidPassword123']);

    $response->assertRedirectToRoute('two-factor.login');
    $response->assertSessionHas('login.id', $user->getKey());
    $this->assertGuest();
});

it('signs a user out and redirects to the root when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)->call('POST', '/logout');

    $response->assertRedirect('/');
    $this->assertGuest();
});

it('registers a user and redirects to the home page when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    Notification::fake();

    $response = $this->call('POST', '/register', [
        'name' => 'New User',
        'email' => 'newuser@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]);

    $response->assertRedirect('/home');
    expect(HostUser::query()->where('email', 'newuser@example.com')->exists())->toBeTrue();
    $this->assertAuthenticated();
});

it('sends a reset link and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    Notification::fake();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'resetme@example.com']);

    $response = $this->from('/forgot-stub')->call('POST', '/forgot-password', ['email' => 'resetme@example.com']);

    $response->assertRedirect('/forgot-stub');
    $response->assertSessionHas('status', trans(Password::RESET_LINK_SENT));
    Notification::assertSentTo($user, ResetPasswordNotification::class);
});

it('resets the password and redirects to the sign-in screen with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => 'resetpass@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);
    $token = Password::createToken($user);

    $response = $this->call('POST', '/reset-password', [
        'token' => $token,
        'email' => 'resetpass@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertRedirect(Screens::path('login'));
    $response->assertSessionHas('status', trans(Password::PASSWORD_RESET));
    expect(Hash::check('NewValidPassword123', (string) $user->refresh()->getAuthPassword()))->toBeTrue();
});

it('verifies the email address and redirects to the home page with the verified flag when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email_verified_at' => null]);
    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $response = $this->actingAs($user)->call('GET', $url);

    $response->assertRedirect('/home?verified=1');
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});

it('sends a verification link and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    Notification::fake();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email_verified_at' => null]);

    $response = $this->actingAs($user)->from('/verify-stub')->call('POST', '/email/verification-notification');

    $response->assertRedirect('/verify-stub');
    $response->assertSessionHas('status', 'verification-link-sent');
    Notification::assertSentTo($user, VerifyEmail::class);
});

it('answers the password confirmation status with JSON when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $unconfirmed = $this->actingAs($user)->call('GET', '/user/confirmed-password-status');
    $unconfirmed->assertOk();
    expect($unconfirmed->json('confirmed'))->toBeFalse();

    $confirmed = $this->withSession(['auth.password_confirmed_at' => time()])->call('GET', '/user/confirmed-password-status');
    $confirmed->assertOk();
    expect($confirmed->json('confirmed'))->toBeTrue();
});

it('confirms the password and redirects to the home page when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);

    $response = $this->actingAs($user)->call('POST', '/user/confirm-password', ['password' => 'ValidPassword123']);

    $response->assertRedirect('/home');
    $response->assertSessionHas('auth.password_confirmed_at');
});

it('refuses a wrong password and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);

    $response = $this->actingAs($user)->from('/confirm-stub')->call('POST', '/user/confirm-password', ['password' => 'WrongPassword123']);

    $response->assertRedirect('/confirm-stub');
    $response->assertSessionHasErrors('password');
    $response->assertSessionMissing('auth.password_confirmed_at');
});

it('refuses a wrong password and redirects back with the login error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);

    $response = $this->from('/login-stub')->call('POST', '/login', [
        'login_identifier' => $user->email,
        'password' => 'WrongPassword123',
    ]);

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors(['login_identifier' => trans('auth.failed')]);
    $this->assertGuest();
});

it('refuses a suspended user and redirects back with the suspended message when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_'.$user->getKey(),
        'suspended_at' => now(),
    ]);

    $response = $this->from('/login-stub')->call('POST', '/login', [
        'login_identifier' => $user->email,
        'password' => 'ValidPassword123',
    ]);

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors(['login_identifier' => __('Your account is suspended.')]);
    $this->assertGuest();
});

it('refuses a login without fields and redirects back with the errors when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();

    $response = $this->from('/login-stub')->call('POST', '/login', []);

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors(['login_identifier', 'password']);
});

it('refuses a registration with a known email and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    Notification::fake();
    HostUser::factory()->create(['email' => 'taken@example.com']);

    $response = $this->from('/register-stub')->call('POST', '/register', [
        'name' => 'Second User',
        'email' => 'taken@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]);

    $response->assertRedirect('/register-stub');
    $response->assertSessionHasErrors('email');
    expect(HostUser::query()->where('email', 'taken@example.com')->count())->toBe(1);
    $this->assertGuest();
});

it('refuses a malformed email for a reset link and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    Notification::fake();

    $response = $this->from('/forgot-stub')->call('POST', '/forgot-password', [
        'email' => 'not-an-email',
    ]);

    $response->assertRedirect('/forgot-stub');
    $response->assertSessionHasErrors('email');
    Notification::assertNothingSent();
});

it('answers an unknown email for a reset link like a known one when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    Notification::fake();

    $response = $this->from('/forgot-stub')->call('POST', '/forgot-password', [
        'email' => 'unknown@example.com',
    ]);

    $response->assertRedirect('/forgot-stub');
    $response->assertSessionHas('status', trans(Password::RESET_LINK_SENT));
    $response->assertSessionHasNoErrors();
    Notification::assertNothingSent();
});

it('refuses a reset with a wrong token and redirects back with the invalid token error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => 'resetpass@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);

    $response = $this->from('/reset-stub')->call('POST', '/reset-password', [
        'token' => 'wrong-token',
        'email' => 'resetpass@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertRedirect('/reset-stub');
    $response->assertSessionHasErrors(['email' => trans(Password::INVALID_TOKEN)]);
    expect(Hash::check('OldPassword123', (string) $user->refresh()->getAuthPassword()))->toBeTrue();
});

it('refuses a reset for an unknown email with the same invalid token error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();

    $response = $this->from('/reset-stub')->call('POST', '/reset-password', [
        'token' => 'wrong-token',
        'email' => 'nobody@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertRedirect('/reset-stub');
    $response->assertSessionHasErrors(['email' => trans(Password::INVALID_TOKEN)]);
});

it('refuses a reset with a password that fails the rules and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => 'resetpass@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);
    $token = Password::createToken($user);

    $response = $this->from('/reset-stub')->call('POST', '/reset-password', [
        'token' => $token,
        'email' => 'resetpass@example.com',
        'password' => 'short1',
        'password_confirmation' => 'short1',
    ]);

    $response->assertRedirect('/reset-stub');
    $response->assertSessionHasErrors('password');
    expect(Hash::check('OldPassword123', (string) $user->refresh()->getAuthPassword()))->toBeTrue();
});

it('refuses a verification link with a tampered signature with 403 when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email_verified_at' => null]);
    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $response = $this->actingAs($user)->call('GET', $url.'tampered');

    $response->assertForbidden();
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
});

it('redirects a guest to the login page on the signed-in credential routes when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email_verified_at' => null]);
    $signedUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $routes = [
        ['POST', '/logout'],
        ['POST', '/email/verification-notification'],
        ['POST', '/user/confirm-password'],
        ['GET', '/user/confirmed-password-status'],
        ['GET', $signedUrl],
    ];

    $failures = [];
    foreach ($routes as [$method, $uri]) {
        $response = $this->call($method, $uri);
        if ($response->getStatusCode() !== 302 || $response->headers->get('Location') !== route('login')) {
            $failures[] = [$method, $uri];
        }
    }

    expect($failures)->toBe([]);
});

function httpSurfaceUserWithUnconfirmedSecret(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $provider = app(TwoFactorAuthenticationProvider::class);
    $secret = Fortify::currentEncrypter()->encrypt($provider->generateSecretKey(16));

    $codes = json_encode(
        array_map(
            fn () => RecoveryCode::generate(),
            range(1, 8)
        )
    );

    DB::table('users')
        ->where('id', $user->getKey())
        ->update([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) $codes),
        ]);

    $user->refresh();

    return $user;
}

function httpSurfaceUserWithConfirmedSecret(?string $password = null): HostUser
{
    $attributes = $password !== null ? ['password' => Hash::make($password)] : [];
    /** @var HostUser $user */
    $user = HostUser::factory()->create($attributes);

    $provider = app(TwoFactorAuthenticationProvider::class);
    $secret = Fortify::currentEncrypter()->encrypt($provider->generateSecretKey(16));

    $codes = json_encode(
        array_map(
            fn () => RecoveryCode::generate(),
            range(1, 8)
        )
    );

    DB::table('users')
        ->where('id', $user->getKey())
        ->update([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) $codes),
            'two_factor_confirmed_at' => now(),
        ]);

    $user->refresh();

    return $user;
}

it('changes the password and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    httpSurfaceInvitations();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('password')]);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('PUT', '/user/password', [
            'current_password' => 'password',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'password-updated');
    expect(Hash::check('NewValidPassword123', (string) $user->refresh()->getAuthPassword()))->toBeTrue();
});

it('refuses a wrong current password and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('password')]);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('PUT', '/user/password', [
            'current_password' => 'WrongPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors('current_password');
    expect(Hash::check('password', (string) $user->refresh()->getAuthPassword()))->toBeTrue();
});

it('refuses a new password that fails the rules and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('password')]);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('PUT', '/user/password', [
            'current_password' => 'password',
            'password' => 'short1',
            'password_confirmation' => 'short1',
        ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors('password');
});

it('updates the name and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['name' => 'Old Name', 'email' => 'user@example.com']);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('PUT', '/user/profile-information', [
            'name' => 'New Name',
            'email' => 'user@example.com',
        ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'profile-information-updated');
    expect($user->refresh()->name)->toBe('New Name');
});

it('requests the email change, leaves the address and the verification, and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    Notification::fake();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => now()]);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('PUT', '/user/profile-information', [
            'name' => $user->name,
            'email' => 'new@example.com',
        ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'profile-information-updated');
    $user->refresh();
    expect($user->email)->toBe('old@example.com')
        ->and($user->email_verified_at)->not->toBeNull();
    $pending = PendingEmailChange::query()->forUser($user)->pending()->get();
    expect($pending)->toHaveCount(1)
        ->and($pending->first()?->new_email)->toBe('new@example.com');
});

it('refuses a duplicate email and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    HostUser::factory()->create(['email' => 'taken@example.com']);
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'mine@example.com']);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('PUT', '/user/profile-information', [
            'name' => $user->name,
            'email' => 'taken@example.com',
        ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors('email');
    expect($user->refresh()->email)->toBe('mine@example.com');
});

it('enables two-factor authentication and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('POST', '/user/two-factor-authentication');

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'two-factor-authentication-enabled');
    $secret = DB::table('users')->where('id', $user->getKey())->value('two_factor_secret');
    $confirmed = DB::table('users')->where('id', $user->getKey())->value('two_factor_confirmed_at');
    expect($secret)->not->toBeNull()
        ->and($confirmed)->toBeNull();
});

it('confirms two-factor authentication with a good code and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $user = httpSurfaceUserWithUnconfirmedSecret();
    $secret = (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_secret');
    $rawSecret = Fortify::currentEncrypter()->decrypt($secret);
    $code = app(Google2FA::class)->getCurrentOtp($rawSecret);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('POST', '/user/confirmed-two-factor-authentication', ['code' => $code]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'two-factor-authentication-confirmed');
    $confirmed = DB::table('users')->where('id', $user->getKey())->value('two_factor_confirmed_at');
    expect($confirmed)->not->toBeNull();
});

it('refuses a bad confirmation code and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $user = httpSurfaceUserWithUnconfirmedSecret();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('POST', '/user/confirmed-two-factor-authentication', ['code' => '000000']);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors('code', null, 'confirmTwoFactorAuthentication');
    $confirmed = DB::table('users')->where('id', $user->getKey())->value('two_factor_confirmed_at');
    expect($confirmed)->toBeNull();
});

it('disables two-factor authentication and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $user = httpSurfaceUserWithConfirmedSecret();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('DELETE', '/user/two-factor-authentication');

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'two-factor-authentication-disabled');
    $secret = DB::table('users')->where('id', $user->getKey())->value('two_factor_secret');
    expect($secret)->toBeNull();
});

it('regenerates the recovery codes and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $user = httpSurfaceUserWithConfirmedSecret();
    $codesBeforeRaw = (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_recovery_codes');
    $codesBefore = json_decode(Fortify::currentEncrypter()->decrypt($codesBeforeRaw), true);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('POST', '/user/two-factor-recovery-codes');

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'recovery-codes-generated');
    $codesAfterRaw = (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_recovery_codes');
    $codesAfter = json_decode(Fortify::currentEncrypter()->decrypt($codesAfterRaw), true);
    expect($codesAfter)->not->toBe($codesBefore)
        ->and($codesAfter)->toHaveCount(8);
});

it('signs in with a recovery code at the challenge and redirects to the home page when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    app('router')->get('/two-factor-stub', fn (): string => '')->name('two-factor.login');
    app('router')->getRoutes()->refreshNameLookups();

    $user = httpSurfaceUserWithConfirmedSecret('ValidPassword123');
    $codesRaw = (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_recovery_codes');
    /** @var list<string> $codes */
    $codes = json_decode(Fortify::currentEncrypter()->decrypt($codesRaw), true);
    $recoveryCode = $codes[0];

    $loginResponse = $this->call('POST', '/login', [
        'login_identifier' => $user->email,
        'password' => 'ValidPassword123',
    ]);
    $loginResponse->assertRedirectToRoute('two-factor.login');

    $response = $this->call('POST', '/two-factor-challenge', [
        'recovery_code' => $recoveryCode,
    ]);

    $response->assertRedirect('/home');
    $this->assertAuthenticatedAs($user);
});

it('refuses a bad code at the challenge and redirects to the challenge page with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    app('router')->get('/two-factor-stub', fn (): string => '')->name('two-factor.login');
    app('router')->getRoutes()->refreshNameLookups();

    $user = httpSurfaceUserWithConfirmedSecret('ValidPassword123');

    $loginResponse = $this->call('POST', '/login', [
        'login_identifier' => $user->email,
        'password' => 'ValidPassword123',
    ]);
    $loginResponse->assertRedirectToRoute('two-factor.login');

    $response = $this->call('POST', '/two-factor-challenge', [
        'code' => '000000',
    ]);

    $response->assertRedirectToRoute('two-factor.login');
    $response->assertSessionHasErrors('code');
    $this->assertGuest();
});

it('answers the two-factor qr code, secret key and recovery codes with JSON when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    $user = httpSurfaceUserWithConfirmedSecret();
    $secret = (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_secret');
    $rawSecret = Fortify::currentEncrypter()->decrypt($secret);

    // The QR code and the secret key are given only while the secret is not confirmed.
    DB::table('users')->where('id', $user->getKey())->update(['two_factor_confirmed_at' => null]);
    $user->refresh();

    $qrResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/two-factor-qr-code');
    $qrResponse->assertOk();
    expect($qrResponse->json())->toHaveKeys(['svg', 'url']);

    $keyResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/two-factor-secret-key');
    $keyResponse->assertOk();
    expect($keyResponse->json('secretKey'))->toBe($rawSecret);

    DB::table('users')->where('id', $user->getKey())->update(['two_factor_confirmed_at' => now()]);
    $user->refresh();

    $recoveryResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/two-factor-recovery-codes');
    $recoveryResponse->assertOk();
    /** @var list<string> $codes */
    $codes = $recoveryResponse->json();
    expect($codes)->toBeArray()->toHaveCount(8);
    foreach ($codes as $code) {
        expect($code)->toBeString();
    }
});

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function httpSurfacePostBody(TestCase $test, string $uri, array $body): TestResponse
{
    return $test->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

/**
 * @param  array<string, mixed>  $credential
 * @return TestResponse<Response>
 */
function httpSurfacePostCredential(TestCase $test, string $uri, array $credential): TestResponse
{
    return httpSurfacePostBody($test, $uri, ['credential' => $credential]);
}

function httpSurfaceRegisterPasskey(TestCase $test, HostUser $user, SoftwareAuthenticator $authenticator): void
{
    $optionsResponse = $test->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options');

    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $credential = $authenticator->register($options);

    $test->postJson('/user/passkeys', ['name' => 'My Key', 'credential' => $credential])
        ->assertOk();
}

function httpSurfaceSignOut(TestCase $test): void
{
    $test->postJson('/logout');
    $test->flushSession();
    Auth::forgetGuards();
}

it('answers the passkey sign-in options with JSON and the challenge when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();

    $response = $this->call('GET', '/passkeys/login/options');

    $response->assertOk();
    $response->assertJsonStructure(['options' => ['challenge']]);
    $response->assertSessionHas('passkey.verification_options');
});

it('signs a user in with a passkey and redirects to the home page when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $user, $authenticator);
    httpSurfaceSignOut($this);

    $optionsResponse = $this->call('GET', '/passkeys/login/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $assertion = $authenticator->assert($options);

    $response = httpSurfacePostCredential($this, '/passkeys/login', $assertion);

    $response->assertRedirect('/home');
    $this->assertAuthenticatedAs($user);
    $passkey = $user->passkeys()->where('credential_id', $authenticator->credentialId())->first();
    expect($passkey)->not->toBeNull();
    assert($passkey instanceof Passkey);
    expect($passkey->last_used_at)->not->toBeNull();
});

it('signs a user in with a passkey and redirects to the intended destination when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $user, $authenticator);
    httpSurfaceSignOut($this);

    $this->withSession(['url.intended' => 'http://localhost/dashboard-stub']);
    $optionsResponse = $this->call('GET', '/passkeys/login/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $assertion = $authenticator->assert($options);

    $response = httpSurfacePostCredential($this, '/passkeys/login', $assertion);

    $response->assertRedirect('/dashboard-stub');
    $this->assertAuthenticatedAs($user);
});

it('refuses a passkey sign-in with a bad signature and redirects back with the uniform error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $user, $authenticator);
    httpSurfaceSignOut($this);

    $optionsResponse = $this->call('GET', '/passkeys/login/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $corruptAssertion = $authenticator->assert($options, corruptSignature: true);

    $this->from('/login-stub');
    $response = httpSurfacePostCredential($this, '/passkeys/login', $corruptAssertion);

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors(['credential' => 'Unable to verify passkey. Please try again.']);
    $this->assertGuest();
});

it('refuses a passkey sign-in with an unknown passkey and redirects back with the same error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    $fakeOptions = [
        'challenge' => Base64UrlSafe::encodeUnpadded(random_bytes(32)),
        'rp' => ['id' => 'localhost'],
        'user' => ['id' => Base64UrlSafe::encodeUnpadded((string) $user->getKey())],
    ];
    $authenticator->register($fakeOptions);

    $optionsResponse = $this->call('GET', '/passkeys/login/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $unknownAssertion = $authenticator->assert($options);

    $this->from('/login-stub');
    $response = httpSurfacePostCredential($this, '/passkeys/login', $unknownAssertion);

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors(['credential' => 'Unable to verify passkey. Please try again.']);
    $this->assertGuest();
});

it('refuses a passkey sign-in of a suspended user and redirects back with the suspended message when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $user, $authenticator);

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_'.$user->getKey(),
        'suspended_at' => now(),
    ]);

    httpSurfaceSignOut($this);

    $optionsResponse = $this->call('GET', '/passkeys/login/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $assertion = $authenticator->assert($options);

    $this->from('/login-stub');
    $response = httpSurfacePostCredential($this, '/passkeys/login', $assertion);

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors(['credential' => __('Your account is suspended.')]);
    $this->assertGuest();
});

it('refuses a passkey sign-in without a credential and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();

    $response = $this->from('/login-stub')->call('POST', '/passkeys/login');

    $response->assertRedirect('/login-stub');
    $response->assertSessionHasErrors('credential');
    $this->assertGuest();
});

it('answers the passkey confirmation options with JSON when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)->call('GET', '/passkeys/confirm/options');

    $response->assertOk();
    $response->assertJsonStructure(['options' => ['challenge']]);
});

it('confirms with a passkey and redirects to the root when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $user, $authenticator);

    $this->flushSession();
    Auth::forgetGuards();

    $optionsResponse = $this->actingAs($user)->call('GET', '/passkeys/confirm/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $assertion = $authenticator->assert($options);

    $this->actingAs($user);
    expect(session()->has('auth.password_confirmed_at'))->toBeFalse();

    $response = httpSurfacePostCredential($this, '/passkeys/confirm', $assertion);

    expect(session()->has('auth.password_confirmed_at'))->toBeTrue();
    $response->assertRedirect('/');
});

it('refuses a passkey confirmation with the passkey of another user and redirects back with the uniform error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();
    $authenticatorB = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $userB, $authenticatorB);

    $this->flushSession();
    Auth::forgetGuards();

    $optionsResponse = $this->actingAs($userA)->call('GET', '/passkeys/confirm/options');
    $optionsResponse->assertOk();
    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $assertionB = $authenticatorB->assert($options);

    $this->actingAs($userA);
    $this->from('/settings-stub');
    $response = httpSurfacePostCredential($this, '/passkeys/confirm', $assertionB);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors(['credential' => 'Unable to verify passkey. Please try again.']);
    expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
});

it('redirects a guest to the login page on the passkey confirmation routes when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();

    $routes = [
        ['GET', '/passkeys/confirm/options'],
        ['POST', '/passkeys/confirm'],
    ];

    $failures = [];
    foreach ($routes as [$method, $uri]) {
        $response = $this->call($method, $uri);
        if ($response->getStatusCode() !== 302 || $response->headers->get('Location') !== route('login')) {
            $failures[] = [$method, $uri];
        }
    }

    expect($failures)->toBe([]);
});

it('answers the passkey registration options with JSON and the challenge when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/passkeys/options');

    $response->assertOk();
    $response->assertJsonStructure(['options' => ['challenge']]);
    $response->assertSessionHas('passkey.registration_options');
});

it('registers a passkey and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/passkeys/options');
    $optionsResponse->assertOk();

    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $credential = $authenticator->register($options);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub');

    $response = httpSurfacePostBody($this, '/user/passkeys', [
        'name' => 'My Key',
        'credential' => $credential,
    ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'passkey-registered');

    $passkey = $user->passkeys()->where('credential_id', $authenticator->credentialId())->first();
    expect($passkey)->not->toBeNull();
    assert($passkey instanceof Passkey);
    expect($passkey->name)->toBe('My Key');
});

it('refuses a passkey registration with a wrong challenge and redirects back with the uniform error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/passkeys/options');
    $optionsResponse->assertOk();

    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $options['challenge'] = Base64UrlSafe::encodeUnpadded(random_bytes(32));
    $credential = $authenticator->register($options);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub');

    $response = httpSurfacePostBody($this, '/user/passkeys', [
        'name' => 'My Key',
        'credential' => $credential,
    ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors(['credential' => 'Unable to register passkey. Please try again.']);
    expect($user->passkeys()->count())->toBe(0);
});

it('refuses a passkey registration without a name and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub');

    $response = httpSurfacePostBody($this, '/user/passkeys', ['credential' => []]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors('name');
});

it('refuses a passkey registration without a prior options request and redirects back with the error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    $fakeOptions = [
        'challenge' => Base64UrlSafe::encodeUnpadded(random_bytes(32)),
        'rp' => ['id' => 'localhost'],
        'user' => ['id' => Base64UrlSafe::encodeUnpadded((string) $user->getKey())],
    ];
    $credential = $authenticator->register($fakeOptions);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub');

    $response = httpSurfacePostBody($this, '/user/passkeys', [
        'name' => 'My Key',
        'credential' => $credential,
    ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors('credential');
    expect($user->passkeys()->count())->toBe(0);
});

it('deletes a passkey and redirects back with the status when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Key to Delete',
        'credential_id' => 'cred-to-delete-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub')
        ->call('DELETE', "/user/passkeys/{$passkey->getKey()}");

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHas('status', 'passkey-deleted');
    expect($user->passkeys()->count())->toBe(0);
});

it('forbids deleting a passkey of another user with 403 when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();
    $passkeyB = $userB->passkeys()->create([
        'name' => 'User B Key',
        'credential_id' => 'cred-b-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $response = $this->actingAs($userA)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('DELETE', "/user/passkeys/{$passkeyB->getKey()}");

    $response->assertForbidden();
    expect($userB->passkeys()->count())->toBe(1);
});

it('answers deleting an unknown passkey with 404 when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)
        ->call('DELETE', '/user/passkeys/999999');

    $response->assertNotFound();
});

it('redirects to the password confirmation page on the passkey registration routes when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Existing Key',
        'credential_id' => 'cred-existing-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $this->actingAs($user);

    $failures = [];

    $optionsResponse = $this->call('GET', '/user/passkeys/options');
    if ($optionsResponse->getStatusCode() !== 302 || $optionsResponse->headers->get('Location') !== route('password.confirm')) {
        $failures[] = ['GET', '/user/passkeys/options'];
    }

    $this->from('/settings-stub');
    $storeResponse = httpSurfacePostBody($this, '/user/passkeys', ['name' => 'New Key', 'credential' => []]);
    if ($storeResponse->getStatusCode() !== 302 || $storeResponse->headers->get('Location') !== route('password.confirm')) {
        $failures[] = ['POST', '/user/passkeys'];
    }

    $deleteResponse = $this->call('DELETE', "/user/passkeys/{$passkey->getKey()}");
    if ($deleteResponse->getStatusCode() !== 302 || $deleteResponse->headers->get('Location') !== route('password.confirm')) {
        $failures[] = ['DELETE', "/user/passkeys/{$passkey->getKey()}"];
    }

    expect($failures)->toBe([])
        ->and($user->passkeys()->count())->toBe(1);
});

it('redirects a guest to the login page on the passkey registration routes when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Guest Target Key',
        'credential_id' => 'cred-guest-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $failures = [];

    $optionsResponse = $this->call('GET', '/user/passkeys/options');
    if ($optionsResponse->getStatusCode() !== 302 || $optionsResponse->headers->get('Location') !== route('login')) {
        $failures[] = ['GET', '/user/passkeys/options'];
    }

    $this->from('/settings-stub');
    $storeResponse = httpSurfacePostBody($this, '/user/passkeys', ['name' => 'New Key', 'credential' => []]);
    if ($storeResponse->getStatusCode() !== 302 || $storeResponse->headers->get('Location') !== route('login')) {
        $failures[] = ['POST', '/user/passkeys'];
    }

    $deleteResponse = $this->call('DELETE', "/user/passkeys/{$passkey->getKey()}");
    if ($deleteResponse->getStatusCode() !== 302 || $deleteResponse->headers->get('Location') !== route('login')) {
        $failures[] = ['DELETE', "/user/passkeys/{$passkey->getKey()}"];
    }

    expect($failures)->toBe([]);
});

function httpSurfaceAnyUri(Route $route): string
{
    return '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
}

it('answers a request without Accept: application/json with 429 and a Retry-After header on every throttled route once its limiter allows no more', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    Notification::fake();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $routes = array_values(array_filter(
        app('router')->getRoutes()->getRoutes(),
        fn (Route $route): bool => httpSurfaceHasMiddleware($route, 'throttle:'),
    ));

    $checked = array_map(fn (Route $route): string => (string) $route->getName(), $routes);
    expect($checked)->not->toBeEmpty()->toContain('passkey.destroy');

    /** @var array<string, string> $limiters */
    $limiters = (array) config('identity.limiters');
    $failures = [];

    foreach ($routes as $route) {
        $throttleMiddleware = null;
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'throttle:')) {
                $throttleMiddleware = $middleware;
                break;
            }
        }

        $limiterName = substr((string) $throttleMiddleware, strlen('throttle:'));
        $key = array_search($limiterName, $limiters, true);
        if ($key === false) {
            $failures[] = "{$route->getName()}: unknown limiter";

            continue;
        }

        config()->set("identity.rate_limits.{$key}.attempts", 1);
        Cache::flush();

        $uri = httpSurfaceAnyUri($route);
        $method = $route->methods()[0];
        $isGuest = httpSurfaceHasMiddleware($route, 'guest:');

        if ($isGuest) {
            Auth::forgetGuards();
            $this->call($method, $uri);
            Auth::forgetGuards();
            $second = $this->call($method, $uri);
        } else {
            $this->actingAs($user);
            $this->call($method, $uri);
            $this->actingAs($user);
            $second = $this->call($method, $uri);
        }

        $status = $second->getStatusCode();
        $retryAfter = $second->headers->get('Retry-After');
        $hasRetryAfter = $retryAfter !== null;

        if ($status !== 429) {
            $suffix = ! $hasRetryAfter ? ', no Retry-After' : '';
            $failures[] = "{$route->getName()}: {$status}{$suffix}";
        } elseif (! $hasRetryAfter) {
            $failures[] = "{$route->getName()}: {$status}, no Retry-After";
        }
    }

    expect($failures)->toBe([]);
});

it('redirects a signed-in user away from every guest route in both forms', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $this->actingAs($user);

    $routes = array_values(array_filter(
        app('router')->getRoutes()->getRoutes(),
        fn (Route $route): bool => httpSurfaceHasMiddleware($route, 'guest:'),
    ));

    $checked = array_map(fn (Route $route): string => (string) $route->getName(), $routes);
    expect($checked)->not->toBeEmpty()->toContain('passkey.login-options');

    $targetUrl = url('/');
    $failures = [];

    foreach ($routes as $route) {
        $method = $route->methods()[0];
        $uri = httpSurfaceAnyUri($route);

        $pageResponse = $this->call($method, $uri);
        $pageLoc = (string) $pageResponse->headers->get('Location');
        if ($pageResponse->getStatusCode() !== 302) {
            $failures[] = "{$route->getName()} page: {$pageResponse->getStatusCode()} {$pageLoc}";
        } elseif ($pageLoc !== $targetUrl) {
            $failures[] = "{$route->getName()} page: {$pageResponse->getStatusCode()} {$pageLoc}";
        }

        $jsonResponse = $this->json($method, $uri);
        $jsonLoc = (string) $jsonResponse->headers->get('Location');
        if ($jsonResponse->getStatusCode() !== 302) {
            $failures[] = "{$route->getName()} json: {$jsonResponse->getStatusCode()} {$jsonLoc}";
        } elseif ($jsonLoc !== $targetUrl) {
            $failures[] = "{$route->getName()} json: {$jsonResponse->getStatusCode()} {$jsonLoc}";
        }
    }

    expect($failures)->toBe([]);
});

it('refuses a passkey credential that is registered already and redirects back with the uniform error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $userA, $authenticator);

    $optionsResponse = $this->actingAs($userA)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/passkeys/options');
    $optionsResponse->assertOk();

    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $credential = $authenticator->register($options, reuseCredentialId: true);

    $this->actingAs($userA)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub');

    $response = httpSurfacePostBody($this, '/user/passkeys', [
        'name' => 'Second',
        'credential' => $credential,
    ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors(['credential' => 'Unable to register passkey. Please try again.']);
    expect($userA->passkeys()->count())->toBe(1);
});

it('refuses a passkey credential that belongs to another user with the same uniform error when JSON is not asked for', function () {
    /** @var TestCase $this */
    httpSurfacePages();
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;
    httpSurfaceRegisterPasskey($this, $userA, $authenticator);

    $optionsResponse = $this->actingAs($userB)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->call('GET', '/user/passkeys/options');
    $optionsResponse->assertOk();

    /** @var array<string, mixed> $options */
    $options = $optionsResponse->json('options');
    $credential = $authenticator->register($options, reuseCredentialId: true);

    $this->actingAs($userB)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->from('/settings-stub');

    $response = httpSurfacePostBody($this, '/user/passkeys', [
        'name' => 'Second',
        'credential' => $credential,
    ]);

    $response->assertRedirect('/settings-stub');
    $response->assertSessionHasErrors(['credential' => 'Unable to register passkey. Please try again.']);
    expect($userB->passkeys()->count())->toBe(0)
        ->and($userA->passkeys()->count())->toBe(1);
});
