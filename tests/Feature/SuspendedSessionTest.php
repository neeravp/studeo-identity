<?php

declare(strict_types=1);

use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use RuntimeException;
use Studeo\Identity\Http\Middleware\EnsureUserIsNotSuspended;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\Support\RouteSweep;
use Studeo\Identity\Tests\TestCase;

function sessionGuardCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function sessionGuardCreateProfile(HostUser $user, ?string $suspendedAt = null): UserProfile
{
    /** @var UserProfile $profile */
    $profile = UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'session_guard_'.$user->getKey(),
        'suspended_at' => $suspendedAt,
    ]);

    return $profile;
}

it('refuses a signed-in user who has been suspended and signs them out', function () {
    /** @var TestCase $this */
    $user = sessionGuardCreateUser();
    sessionGuardCreateProfile($user, suspendedAt: null);

    $guard = (string) config('fortify.guard');
    $this->actingAs($user, $guard);

    UserProfile::query()->where('user_id', $user->getKey())->update(['suspended_at' => now()]);

    $firstResponse = $this->getJson('/user/confirmed-password-status');
    $firstResponse->assertStatus(403)
        ->assertJson(['message' => __('Your account is suspended.')]);

    $secondResponse = $this->getJson('/user/confirmed-password-status');
    $secondResponse->assertStatus(401);
    $this->assertGuest($guard);
});

it('lets a user who is not suspended through', function () {
    /** @var TestCase $this */
    $user = sessionGuardCreateUser();
    sessionGuardCreateProfile($user, suspendedAt: null);

    $guard = (string) config('fortify.guard');
    $this->actingAs($user, $guard);

    $response = $this->getJson('/user/confirmed-password-status');
    $response->assertOk();
    $this->assertAuthenticatedAs($user, $guard);
});

it('lets a user without a profile through', function () {
    /** @var TestCase $this */
    $user = sessionGuardCreateUser();

    $guard = (string) config('fortify.guard');
    $this->actingAs($user, $guard);

    $response = $this->getJson('/user/confirmed-password-status');
    $response->assertOk();
    $this->assertAuthenticatedAs($user, $guard);
});

it("leaves a guest to the route's own answer", function () {
    /** @var TestCase $this */
    $response = $this->getJson('/user/confirmed-password-status');
    $response->assertStatus(401);
});

it('appends the middleware to the web group after AuthenticateSession', function () {
    /** @var TestCase $this */
    $this->getJson('/user/confirmed-password-status');

    $route = app('router')->getRoutes()->getByName('password.confirmation')
        ?? throw new RuntimeException('Route [password.confirmation] not found.');
    $stack = app('router')->gatherRouteMiddleware($route);

    $positions = array_flip($stack);
    expect($positions)->toHaveKeys([AuthenticateSession::class, EnsureUserIsNotSuspended::class])
        ->and($positions[AuthenticateSession::class])->toBeLessThan($positions[EnsureUserIsNotSuspended::class]);
});

it('does not refuse a user because another user is suspended', function () {
    /** @var TestCase $this */
    $suspendedUser = sessionGuardCreateUser();
    sessionGuardCreateProfile($suspendedUser, suspendedAt: now()->toISOString());

    $activeUser = sessionGuardCreateUser();
    sessionGuardCreateProfile($activeUser, suspendedAt: null);

    $guard = (string) config('fortify.guard');
    $this->actingAs($activeUser, $guard);

    $response = $this->getJson('/user/confirmed-password-status');
    $response->assertOk();
    $this->assertAuthenticatedAs($activeUser, $guard);
});

it('refuses a suspended user with a live session on the passkey and session routes and signs them out', function (string $method, string $path) {
    /** @var TestCase $this */
    $user = sessionGuardCreateUser();
    sessionGuardCreateProfile($user, suspendedAt: now()->toISOString());

    $passkey = $user->passkeys()->create([
        'name' => 'Suspended Key',
        'credential_id' => 'cred-suspended-session',
        'credential' => ['type' => 'public-key'],
    ]);

    $guard = (string) config('fortify.guard');
    $this->actingAs($user, $guard);

    $this->json($method, str_replace('{passkey}', (string) $passkey->getKey(), $path))
        ->assertStatus(403)
        ->assertJson(['message' => __('Your account is suspended.')]);

    $this->assertGuest($guard);
})->with([
    'passkey.registration-options' => ['GET', '/user/passkeys/options'],
    'passkey.store' => ['POST', '/user/passkeys'],
    'passkey.destroy' => ['DELETE', '/user/passkeys/{passkey}'],
    'passkey.confirm' => ['POST', '/passkeys/confirm'],
    'identity.sessions.index' => ['GET', ApiPath::of('/identity/sessions')],
    'identity.sessions.destroy-others' => ['POST', ApiPath::of('/identity/sessions/logout-others')],
]);

it('refuses a suspended user on every route that needs a signed-in user and signs them out', function () {
    /** @var TestCase $this */
    config()->set('identity.owner_role', 'admin');

    foreach (array_keys((array) config('identity.rate_limits')) as $limiter) {
        config()->set("identity.rate_limits.{$limiter}.attempts", 1000);
    }

    $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    $user = sessionGuardCreateUser();
    $adminRole->users()->attach($user->getKey());
    sessionGuardCreateProfile($user, suspendedAt: now()->toISOString());

    $passkey = $user->passkeys()->create([
        'name' => 'Suspended Sweep Key',
        'credential_id' => 'cred-suspended-sweep',
        'credential' => ['type' => 'public-key'],
    ]);

    $guard = (string) config('fortify.guard');
    $routes = RouteSweep::authRoutes();
    $names = [];
    $differences = [];

    foreach ($routes as $route) {
        $name = (string) $route->getName();
        $names[] = $name;

        Auth::forgetGuards();
        $this->flushSession();
        $this->actingAs($user, $guard);

        $response = $this->json($route->methods()[0], RouteSweep::uri($route, $user, $passkey));

        if ($response->getStatusCode() !== 403 || $response->json('message') !== __('Your account is suspended.')) {
            $differences[] = "{$name}: expected 403 with the suspension message, got ".$response->getStatusCode();
        }

        if (Auth::guard($guard)->check()) {
            $differences[] = "{$name}: the user is still signed in";
        }
    }

    $required = [
        'logout',
        'password.confirmation',
        'password.confirm.store',
        'passkey.destroy',
        'identity.profile.show',
        'identity.sessions.destroy-others',
        'identity.account.destroy',
        'identity.admin.users.suspend',
        'identity.admin.roles.show',
        'identity.users.roles.assign',
        'identity.assignable-roles.index',
    ];

    expect($routes)->not->toBeEmpty()
        ->and(array_values(array_diff($required, $names)))->toBe([])
        ->and($differences)->toBe([]);
});
