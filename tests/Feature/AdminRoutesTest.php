<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Studeo\Identity\Actions\CreateUserAction;
use Studeo\Identity\Data\CreateUserInput;
use Studeo\Identity\Events\UserInvited;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Notifications\UserInvitationNotification;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

function createAdmin(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

it('denies access to administrative user routes with a 403 status code for non-admin users', function (string $routeKey) {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([UserInvited::class]);

    // Another administrator exists
    createAdmin();

    $nonAdmin = HostUser::factory()->create();

    if ($routeKey === 'create') {
        $response = $this->actingAs($nonAdmin)->postJson(ApiPath::of('/identity/admin/users'), [
            'name' => 'Invited User',
            'email' => 'invited@example.com',
            'roles' => [],
        ]);
    } else {
        $target = HostUser::factory()->create();
        $response = $this->actingAs($nonAdmin)->postJson(ApiPath::of("/identity/admin/users/{$target->id}/invitation"));
    }

    $response->assertForbidden();
    Notification::assertNothingSent();
    Event::assertNotDispatched(UserInvited::class);
})->with([
    'create' => 'create',
    'resend' => 'resend',
]);

it('rejects unauthenticated requests to administrative user routes with a 401 status code', function (string $routeKey) {
    /** @var TestCase $this */
    Notification::fake();

    if ($routeKey === 'create') {
        $response = $this->postJson(ApiPath::of('/identity/admin/users'), [
            'name' => 'Invited User',
            'email' => 'invited@example.com',
        ]);
    } else {
        $response = $this->postJson(ApiPath::of('/identity/admin/users/1/invitation'));
    }

    $response->assertUnauthorized();
    Notification::assertNothingSent();
})->with([
    'create' => 'create',
    'resend' => 'resend',
]);

it('requires recent confirmation when accessing administrative user routes', function (string $routeKey, string $confirmationState) {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([UserInvited::class]);

    $admin = createAdmin();
    $timeout = (int) config('identity.confirmation_timeout', 900);

    $session = match ($confirmationState) {
        'absent' => [],
        'expired' => ['auth.password_confirmed_at' => time() - ($timeout + 60)],
        default => [],
    };

    if ($routeKey === 'create') {
        $response = $this->actingAs($admin)
            ->withSession($session)
            ->postJson(ApiPath::of('/identity/admin/users'), [
                'name' => 'Invited User',
                'email' => 'invited@example.com',
                'roles' => [],
            ]);
    } else {
        $target = HostUser::factory()->create();
        $response = $this->actingAs($admin)
            ->withSession($session)
            ->postJson(ApiPath::of("/identity/admin/users/{$target->id}/invitation"));
    }

    $response->assertStatus(423);
    Notification::assertNothingSent();
    Event::assertNotDispatched(UserInvited::class);
})->with([
    'create' => 'create',
    'resend' => 'resend',
])->with([
    'absent' => 'absent',
    'expired' => 'expired',
]);

it('invites a user through the administrative route and answers 201 with the administrative user data', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();
    Role::create(['name' => 'Zeta', 'slug' => 'zeta']);
    Role::create(['name' => 'Alpha', 'slug' => 'alpha']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), [
            'name' => '  Jane Doe  ',
            'email' => '  JANE.DOE@example.com  ',
            'roles' => ['zeta', 'alpha'],
        ]);

    $response->assertStatus(201);

    $json = $response->json();
    expect(array_keys($json))->toBe(['id', 'name', 'username', 'email', 'roles', 'invitation_status'])
        ->and($json['roles'])->toBe(['alpha', 'zeta'])
        ->and($json['invitation_status'])->toBe('pending')
        ->and($json['name'])->toBe('Jane Doe')
        ->and($json['email'])->toBe('jane.doe@example.com')
        ->and($json)->not->toHaveKey('password');

    $userModel = HostUser::query()->where('email', 'jane.doe@example.com')->first();
    expect($userModel)->not->toBeNull();
    assert($userModel instanceof HostUser);
    expect($userModel->profile)->not->toBeNull()
        ->and($userModel->profile?->invited_at)->not->toBeNull();

    Notification::assertSentTo($userModel, UserInvitationNotification::class);
});

it('refuses to invite a user with the owner role with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), [
            'name' => 'Protected Candidate',
            'email' => 'protected@example.com',
            'roles' => ['admin'],
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['roles']);

    expect(HostUser::query()->where('email', 'protected@example.com')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('refuses to invite a user with an unknown role slug with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), [
            'name' => 'Unknown Candidate',
            'email' => 'unknown@example.com',
            'roles' => ['nonexistent-slug'],
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['roles']);

    expect(HostUser::query()->where('email', 'unknown@example.com')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('refuses to invite a user with a duplicate email with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();
    HostUser::factory()->create(['email' => 'duplicate@example.com']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), [
            'name' => 'Second User',
            'email' => 'duplicate@example.com',
            'roles' => [],
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['email']);

    expect(HostUser::query()->where('email', 'duplicate@example.com')->count())->toBe(1);
    Notification::assertNothingSent();
});

it('refuses an invitation request whose fields have the wrong type with a 422 status code', function (array $payload) {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), $payload);

    $response->assertStatus(422);

    expect(HostUser::query()->where('email', 'wrongtype@example.com')->exists())->toBeFalse();
})->with([
    'name an array' => [['name' => ['invalid'], 'email' => 'wrongtype@example.com']],
    'email an array' => [['name' => 'Valid Name', 'email' => ['wrongtype@example.com']]],
    'roles a string' => [['name' => 'Valid Name', 'email' => 'wrongtype@example.com', 'roles' => 'not-an-array']],
    'roles item that is an array' => [['name' => 'Valid Name', 'email' => 'wrongtype@example.com', 'roles' => [['nested']]]],
]);

it('throttles administrative user creation requests to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = createAdmin();

    config()->set('identity.rate_limits.admin', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $payload1 = ['name' => 'User One', 'email' => 'user1@example.com', 'roles' => []];
    $payload2 = ['name' => 'User Two', 'email' => 'user2@example.com', 'roles' => []];
    $payload3 = ['name' => 'User Three', 'email' => 'user3@example.com', 'roles' => []];

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), $payload1)
        ->assertStatus(201);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), $payload2)
        ->assertStatus(201);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/users'), $payload3)
        ->assertStatus(429);
});

it('resends an invitation through the administrative route and answers 204', function () {
    /** @var TestCase $this */
    $admin = createAdmin();

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Pending User',
        'email' => 'pending@example.com',
        'roles' => [],
    ]));

    $user->profile?->forceFill(['invited_at' => now()->subHours(2)])->save();
    $user->refresh();
    $oldInvitedAt = $user->profile?->invited_at;

    Notification::fake();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->id}/invitation"));

    $response->assertNoContent();
    expect($response->getContent())->toBe('');

    $user->refresh();
    expect($user->profile?->invited_at)->not->toBeNull()
        ->and($user->profile?->invited_at?->toIso8601String())->not->toBe($oldInvitedAt?->toIso8601String());

    Notification::assertSentTo($user, UserInvitationNotification::class);
});

it('refuses invitation resend with a 422 status code when the user was never invited', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();
    $user = HostUser::factory()->create();
    app(UserProfileAllocator::class)->allocate($user, null);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->id}/invitation"));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['invitation']);

    Notification::assertNothingSent();
});

it('refuses invitation resend with a 422 status code when the invitation was already accepted', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createAdmin();
    $user = HostUser::factory()->create();
    app(UserProfileAllocator::class)->allocate($user, now()->subDay());
    DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update([
        'invitation_accepted_at' => now(),
    ]);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->id}/invitation"));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['invitation']);

    Notification::assertNothingSent();
});

it('answers 404 to an invitation resend for a user that does not exist', function (string|int $targetId) {
    /** @var TestCase $this */
    $admin = createAdmin();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$targetId}/invitation"));

    $response->assertNotFound();
})->with([
    'missing' => 999999,
    'not a number' => 'abc',
    'out of range' => '9223372036854775808',
]);

it('throttles invitation resend requests to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = createAdmin();

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Throttled Resend',
        'email' => 'throttledresend@example.com',
        'roles' => [],
    ]));

    config()->set('identity.rate_limits.admin', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->id}/invitation"))
        ->assertStatus(204);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->id}/invitation"))
        ->assertStatus(204);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->id}/invitation"))
        ->assertStatus(429);
});

it('answers 501 on both administrative routes when the password reset feature is disabled', function (string $routeKey) {
    /** @var TestCase $this */
    $admin = createAdmin();

    $originalFeatures = config('fortify.features');
    $featuresWithoutReset = array_values(array_diff((array) $originalFeatures, [Features::resetPasswords()]));

    try {
        config()->set('fortify.features', $featuresWithoutReset);

        if ($routeKey === 'create') {
            $response = $this->actingAs($admin)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->postJson(ApiPath::of('/identity/admin/users'), [
                    'name' => 'No Reset',
                    'email' => 'noreset@example.com',
                    'roles' => [],
                ]);
        } else {
            $target = HostUser::factory()->create();
            $response = $this->actingAs($admin)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->postJson(ApiPath::of("/identity/admin/users/{$target->id}/invitation"));
        }

        $response->assertStatus(501);
    } finally {
        config()->set('fortify.features', $originalFeatures);
    }

    expect(HostUser::query()->where('email', 'noreset@example.com')->exists())->toBeFalse();
})->with([
    'create' => 'create',
    'resend' => 'resend',
]);

it('it applies the administrator middleware, confirmation and admin limiter to both administrative routes in that order', function (string $routeName) {
    $routes = Route::getRoutes();
    $route = $routes->getByName($routeName) ?? throw new RuntimeException("Route [{$routeName}] missing.");
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $expectedConfirm = app(ApiRoutes::class)->confirmation();
    $adminLimiterName = (string) config('identity.limiters.admin');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey('identity.admin')
        ->and($positions)->toHaveKey($expectedConfirm)
        ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
        ->and($positions['identity.admin'])->toBeLessThan($positions[$expectedConfirm])
        ->and($positions[$expectedConfirm])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
        ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();
})->with([
    'create' => 'identity.admin.users.store',
    'resend' => 'identity.admin.users.invitation.resend',
]);

it('reads the administrator role at request time through the administrator middleware', function () {
    /** @var TestCase $this */
    Route::middleware('identity.admin')->get('/test-admin-role-request-time', fn () => response()->json(['status' => 'ok']));

    $admin = createAdmin('admin');
    $owner = createAdmin('owner');

    config()->set('identity.owner_role', 'owner');

    $this->actingAs($owner)->getJson('/test-admin-role-request-time')->assertOk();
    $this->actingAs($admin)->getJson('/test-admin-role-request-time')->assertForbidden();
});

it('denies the administrator middleware when no administrator role is configured', function () {
    /** @var TestCase $this */
    Route::middleware('identity.admin')->get('/test-admin-role-empty', fn () => response()->json(['status' => 'ok']));

    $admin = createAdmin('admin');
    config()->set('identity.owner_role', '');

    $this->actingAs($admin)->getJson('/test-admin-role-empty')->assertForbidden();
});

it('answers 401 through the administrator middleware to a guest', function () {
    /** @var TestCase $this */
    Route::middleware('identity.admin')->get('/test-admin-guest', fn () => response()->json(['status' => 'ok']));

    $this->getJson('/test-admin-guest')->assertUnauthorized();
});
