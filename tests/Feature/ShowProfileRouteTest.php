<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function showProfileRouteUser(array $attributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create($attributes);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function showProfileRouteWithProfile(HostUser $user, array $attributes = []): UserProfile
{
    return UserProfile::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'username' => 'prof_'.$user->getKey().'_'.uniqid(),
    ], $attributes));
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->getJson(ApiPath::of('/identity/profile'))->assertUnauthorized();
});

it('answers 200 with the account state of the signed-in user in snake_case', function () {
    /** @var TestCase $this */
    $user = showProfileRouteUser([
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'email_verified_at' => now(),
    ]);
    showProfileRouteWithProfile($user, [
        'username' => 'janedoe',
        'bio' => 'A short bio',
    ]);

    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());

    $response = $this->actingAs($user)->getJson(ApiPath::of('/identity/profile'));

    $response->assertOk();

    $expectedKeys = [
        'id',
        'name',
        'username',
        'email',
        'email_verified',
        'two_factor_enabled',
        'has_passkeys',
        'roles',
        'bio',
        'phone',
        'avatar',
        'avatar_srcset',
        'timezone',
        'pending_email',
    ];

    /** @var array<string, mixed> $data */
    $data = $response->json();

    expect(array_keys($data))->toBe($expectedKeys)
        ->and($response->json('name'))->toBe('Jane Doe')
        ->and($response->json('username'))->toBe('janedoe')
        ->and($response->json('email'))->toBe('jane@example.com')
        ->and($response->json('email_verified'))->toBeTrue()
        ->and($response->json('roles'))->toBe(['editor'])
        ->and($response->json('bio'))->toBe('A short bio')
        ->and($response->json('pending_email'))->toBeNull();
});

it('never takes the user from the request', function () {
    /** @var TestCase $this */
    $signedInUser = showProfileRouteUser();
    showProfileRouteWithProfile($signedInUser, ['username' => 'signedin']);

    $otherUser = showProfileRouteUser();
    showProfileRouteWithProfile($otherUser, ['username' => 'otheruser']);

    $response = $this->actingAs($signedInUser)->getJson(
        ApiPath::of('/identity/profile?user=').$otherUser->getKey().'&id='.$otherUser->getKey()
    );

    $response->assertOk();
    expect($response->json('id'))->toBe((string) $signedInUser->getKey())
        ->and($response->json('username'))->toBe('signedin');
});

it('answers 404 for a user without a profile row', function () {
    /** @var TestCase $this */
    $user = showProfileRouteUser();

    $this->actingAs($user)->getJson(ApiPath::of('/identity/profile'))->assertNotFound();
});

it('throttles the route to the configured account update limit', function () {
    /** @var TestCase $this */
    $user = showProfileRouteUser();
    showProfileRouteWithProfile($user);

    config()->set('identity.rate_limits.account_update', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($user)->getJson(ApiPath::of('/identity/profile'))->assertStatus(200);
    $this->actingAs($user)->getJson(ApiPath::of('/identity/profile'))->assertStatus(200);
    $this->actingAs($user)->getJson(ApiPath::of('/identity/profile'))->assertStatus(429);
});

it('applies authentication and the account update limiter and no confirmation', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.profile.show') ?? throw new RuntimeException('Route missing.');
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $limiterName = (string) config('identity.limiters.account_update');
    $confirmMiddleware = app(ApiRoutes::class)->confirmation();
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey("throttle:{$limiterName}")
        ->and($positions[$authMiddleware])->toBeLessThan($positions["throttle:{$limiterName}"])
        ->and($middleware)->not->toContain($confirmMiddleware)
        ->and(RateLimiter::limiter($limiterName))->not->toBeNull();
});

it('answers the pending email change of the signed-in user in snake_case', function () {
    /** @var TestCase $this */
    $user = showProfileRouteUser();
    showProfileRouteWithProfile($user);

    PendingEmailChange::create([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now(),
    ]);

    $this->actingAs($user)->getJson(ApiPath::of('/identity/profile'))
        ->assertOk()
        ->assertJsonPath('pending_email', ['address' => 'new@example.test', 'confirmed' => false, 'applies_at' => null]);
});
