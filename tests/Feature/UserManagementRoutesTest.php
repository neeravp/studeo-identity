<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Studeo\Identity\Events\UserDeleted;
use Studeo\Identity\Events\UserReinstated;
use Studeo\Identity\Events\UserSuspended;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function userRoutesAdmin(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function userRoutesTarget(bool $suspended = false): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'target_'.$user->getKey().'_'.uniqid(),
        'suspended_at' => $suspended ? now() : null,
    ]);

    return $user;
}

/**
 * @return array{'auth.password_confirmed_at': int}
 */
function userRoutesConfirmedSession(): array
{
    return ['auth.password_confirmed_at' => time()];
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>|null  $session
 * @return TestResponse<Response>
 */
function userRoutesSend(
    TestCase $test,
    string $action,
    ?HostUser $actor,
    string|int $userKey,
    array $payload = [],
    ?array $session = null,
): TestResponse {
    $uri = match ($action) {
        'suspend' => ApiPath::of("/identity/admin/users/{$userKey}/suspension"),
        'reinstate' => ApiPath::of("/identity/admin/users/{$userKey}/reinstatement"),
        'delete' => ApiPath::of("/identity/admin/users/{$userKey}"),
        default => throw new InvalidArgumentException("Unknown action [{$action}]"),
    };

    $client = $test;

    if ($actor !== null) {
        $client = $client->actingAs($actor);
    }

    if ($session !== null) {
        $client = $client->withSession($session);
    }

    if ($action === 'delete') {
        return $client->deleteJson($uri, $payload);
    }

    return $client->postJson($uri, $payload);
}

it('answers 401 to a guest', function (string $action) {
    /** @var TestCase $this */
    $target = userRoutesTarget();

    $response = userRoutesSend($this, $action, null, $target->getKey());

    $response->assertUnauthorized();
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('answers 403 to a user who is not the global administrator and changes nothing', function (string $action) {
    /** @var TestCase $this */
    userRoutesAdmin();
    $nonAdmin = userRoutesTarget();
    $target = userRoutesTarget(suspended: $action === 'reinstate');

    $response = userRoutesSend(
        $this,
        $action,
        $nonAdmin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertForbidden();

    if ($action === 'delete') {
        expect(HostUser::query()->whereKey($target->getKey())->exists())->toBeTrue();
    } elseif ($action === 'suspend') {
        expect($target->profile?->refresh()->isSuspended())->toBeFalse();
    } else {
        expect($target->profile?->refresh()->isSuspended())->toBeTrue();
    }
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('requires recent confirmation and answers 423 without it', function (string $action, string $confirmationState) {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget(suspended: $action === 'reinstate');
    $timeout = (int) config('identity.confirmation_timeout', 900);

    $session = match ($confirmationState) {
        'absent' => [],
        'expired' => ['auth.password_confirmed_at' => time() - ($timeout + 60)],
        default => [],
    };

    $response = userRoutesSend($this, $action, $admin, $target->getKey(), session: $session);

    $response->assertStatus(423);
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
])->with([
    'absent' => 'absent',
    'expired' => 'expired',
]);

it('answers 403 when the target is an administrator', function (string $action) {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $secondAdmin = userRoutesAdmin();

    $response = userRoutesSend(
        $this,
        $action,
        $admin,
        $secondAdmin->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertForbidden();
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('answers 403 when the target is the administrator themselves', function (string $action) {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();

    $response = userRoutesSend(
        $this,
        $action,
        $admin,
        $admin->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertForbidden();
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('answers 404 for a user that does not exist and for a key that is not valid for the user model', function (string $action, string|int $key) {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();

    $response = userRoutesSend(
        $this,
        $action,
        $admin,
        $key,
        session: userRoutesConfirmedSession()
    );

    $response->assertNotFound();
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
])->with([
    'missing' => 999999,
    'not a number' => 'abc',
    'out of range' => '9223372036854775808',
]);

it('answers 422 under reason for a reason longer than 500 characters and changes nothing', function (string $action) {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget(suspended: $action === 'reinstate');

    $response = userRoutesSend(
        $this,
        $action,
        $admin,
        $target->getKey(),
        payload: ['reason' => str_repeat('a', 501)],
        session: userRoutesConfirmedSession()
    );

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    if ($action === 'delete') {
        expect(HostUser::query()->whereKey($target->getKey())->exists())->toBeTrue();
    } elseif ($action === 'suspend') {
        expect($target->profile?->refresh()->isSuspended())->toBeFalse();
    } else {
        expect($target->profile?->refresh()->isSuspended())->toBeTrue();
    }
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('suspends a user and answers 204', function () {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget(suspended: false);

    $response = userRoutesSend(
        $this,
        'suspend',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertNoContent();
    expect($target->profile?->refresh()->isSuspended())->toBeTrue();
});

it('reinstates a suspended user and answers 204', function () {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget(suspended: true);

    $response = userRoutesSend(
        $this,
        'reinstate',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertNoContent();
    expect($target->profile?->refresh()->isSuspended())->toBeFalse();
});

it('deletes a user and answers 204', function () {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget();

    $response = userRoutesSend(
        $this,
        'delete',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertNoContent();
    expect(HostUser::query()->whereKey($target->getKey())->exists())->toBeFalse();
});

it('passes the reason to the event of each action', function (string $action) {
    /** @var TestCase $this */
    Event::fake([UserSuspended::class, UserReinstated::class, UserDeleted::class]);

    $admin = userRoutesAdmin();
    $targetWithReason = userRoutesTarget(suspended: $action === 'reinstate');

    userRoutesSend(
        $this,
        $action,
        $admin,
        $targetWithReason->getKey(),
        payload: ['reason' => 'Management reason note'],
        session: userRoutesConfirmedSession()
    )->assertNoContent();

    $targetWithoutReason = userRoutesTarget(suspended: $action === 'reinstate');

    userRoutesSend(
        $this,
        $action,
        $admin,
        $targetWithoutReason->getKey(),
        payload: [],
        session: userRoutesConfirmedSession()
    )->assertNoContent();

    match ($action) {
        'suspend' => (function () use ($targetWithReason, $targetWithoutReason, $admin): void {
            Event::assertDispatched(UserSuspended::class, fn (UserSuspended $e) => $e->userId === $targetWithReason->getKey()
                && $e->actorId === $admin->getAuthIdentifier()
                && $e->reason === 'Management reason note');
            Event::assertDispatched(UserSuspended::class, fn (UserSuspended $e) => $e->userId === $targetWithoutReason->getKey()
                && $e->actorId === $admin->getAuthIdentifier()
                && $e->reason === null);
        })(),
        'reinstate' => (function () use ($targetWithReason, $targetWithoutReason, $admin): void {
            Event::assertDispatched(UserReinstated::class, fn (UserReinstated $e) => $e->userId === $targetWithReason->getKey()
                && $e->actorId === $admin->getAuthIdentifier()
                && $e->reason === 'Management reason note');
            Event::assertDispatched(UserReinstated::class, fn (UserReinstated $e) => $e->userId === $targetWithoutReason->getKey()
                && $e->actorId === $admin->getAuthIdentifier()
                && $e->reason === null);
        })(),
        'delete' => (function () use ($targetWithReason, $targetWithoutReason, $admin): void {
            Event::assertDispatched(UserDeleted::class, fn (UserDeleted $e) => $e->userId === $targetWithReason->getKey()
                && $e->actorId === $admin->getAuthIdentifier()
                && $e->reason === 'Management reason note');
            Event::assertDispatched(UserDeleted::class, fn (UserDeleted $e) => $e->userId === $targetWithoutReason->getKey()
                && $e->actorId === $admin->getAuthIdentifier()
                && $e->reason === null);
        })(),
        default => null,
    };

})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('answers 422 under user when the user is already suspended', function () {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget(suspended: true);

    $response = userRoutesSend(
        $this,
        'suspend',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'The user is already suspended.']);
});

it('answers 422 under user when the user is not suspended', function () {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    $target = userRoutesTarget(suspended: false);

    $response = userRoutesSend(
        $this,
        'reinstate',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    );

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'The user is not suspended.']);
});

it('applies authentication, the administrator check, confirmation and the admin limiter in that order', function (string $routeName) {
    $routes = Route::getRoutes();
    $route = $routes->getByName($routeName) ?? throw new RuntimeException("Route [{$routeName}] missing.");
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $expectedConfirm = app(ApiRoutes::class)->confirmation();
    $adminLimiterName = (string) config('identity.limiters.admin');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey('identity.admin')
        ->and($positions)->toHaveKey($expectedConfirm)
        ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
        ->and($positions[$authMiddleware])->toBeLessThan($positions['identity.admin'])
        ->and($positions['identity.admin'])->toBeLessThan($positions[$expectedConfirm])
        ->and($positions[$expectedConfirm])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
        ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();
})->with([
    'suspend' => 'identity.admin.users.suspend',
    'reinstate' => 'identity.admin.users.reinstate',
    'delete' => 'identity.admin.users.destroy',
]);

it('throttles each route to the configured admin limit', function (string $action) {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();

    config()->set('identity.rate_limits.admin', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $t1 = userRoutesTarget(suspended: $action === 'reinstate');
    $t2 = userRoutesTarget(suspended: $action === 'reinstate');
    $t3 = userRoutesTarget(suspended: $action === 'reinstate');

    userRoutesSend($this, $action, $admin, $t1->getKey(), session: userRoutesConfirmedSession())->assertStatus(204);
    userRoutesSend($this, $action, $admin, $t2->getKey(), session: userRoutesConfirmedSession())->assertStatus(204);
    userRoutesSend($this, $action, $admin, $t3->getKey(), session: userRoutesConfirmedSession())->assertStatus(429);
})->with([
    'suspend' => 'suspend',
    'reinstate' => 'reinstate',
    'delete' => 'delete',
]);

it('blocks the sign-in of a user suspended through the route and lets them in after the route reinstates them', function () {
    /** @var TestCase $this */
    $admin = userRoutesAdmin();
    /** @var HostUser $target */
    $target = HostUser::factory()->create([
        'email' => 'e2e-suspend@example.com',
        'password' => Hash::make('KnownPassword123!'),
    ]);
    UserProfile::query()->create([
        'user_id' => $target->getKey(),
        'username' => 'e2e_target',
    ]);

    userRoutesSend(
        $this,
        'suspend',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    )->assertNoContent();

    $this->flushSession();
    Auth::forgetGuards();

    $this->postJson('/login', [
        'login_identifier' => 'e2e-suspend@example.com',
        'password' => 'KnownPassword123!',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['login_identifier' => __('Your account is suspended.')]);

    $this->assertGuest();

    userRoutesSend(
        $this,
        'reinstate',
        $admin,
        $target->getKey(),
        session: userRoutesConfirmedSession()
    )->assertNoContent();

    $this->flushSession();
    Auth::forgetGuards();

    $this->postJson('/login', [
        'login_identifier' => 'e2e-suspend@example.com',
        'password' => 'KnownPassword123!',
    ])->assertSuccessful();

    $this->assertAuthenticatedAs($target);
});
