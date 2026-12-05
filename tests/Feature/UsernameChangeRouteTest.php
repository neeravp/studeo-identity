<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
    config()->set('identity.username.min_length', 5);
    config()->set('identity.username.max_length', 20);
    config()->set('identity.username.pattern', '/^[a-z0-9_-]+$/');
    config()->set('identity.username.reserved', ['admin']);
    config()->set('identity.username.cooldown_days', 5);
    config()->set('identity.username.reservation_days', 7);
});

afterEach(function () {
    Carbon::setTestNow();
});

function usernameChangeUser(string $username = 'current_user'): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => $username,
    ]);

    return $user;
}

/**
 * @return array{'auth.password_confirmed_at': int}
 */
function usernameChangeConfirmedSession(): array
{
    return ['auth.password_confirmed_at' => now()->unix()];
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->putJson(ApiPath::of('/identity/username'), ['username' => 'new_username'])
        ->assertUnauthorized();
});

it('requires recent confirmation and answers 423 without it', function (string $confirmationState) {
    /** @var TestCase $this */
    $user = usernameChangeUser('initial_user');
    $timeout = (int) config('identity.confirmation_timeout', 900);

    $session = match ($confirmationState) {
        'absent' => [],
        'expired' => ['auth.password_confirmed_at' => now()->unix() - ($timeout + 60)],
        default => [],
    };

    $response = $this->actingAs($user)->withSession($session)->putJson(ApiPath::of('/identity/username'), [
        'username' => 'attempted_user',
    ]);

    $response->assertStatus(423);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('initial_user');
})->with([
    'absent' => 'absent',
    'expired' => 'expired',
]);

it('changes the username and answers 200 with the stored username', function () {
    /** @var TestCase $this */
    $user = usernameChangeUser('old_user');

    $response = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'new_username',
        ]);

    $response->assertOk()
        ->assertExactJson(['username' => 'new_username']);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('new_username');
});

it('answers with the normalized username', function () {
    /** @var TestCase $this */
    $user = usernameChangeUser('old_user');

    $response = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => '  New_Name ',
        ]);

    $response->assertOk()
        ->assertExactJson(['username' => 'new_name']);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('new_name');
});

it('answers 422 under username when the field is missing or not a string and changes nothing', function (array $payload) {
    /** @var TestCase $this */
    $user = usernameChangeUser('valid_user');

    $response = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['username']);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('valid_user');
})->with([
    'missing' => [[]],
    'an array' => [['username' => ['nested' => 'value']]],
]);

it('answers 422 under username for a username that is not valid', function () {
    /** @var TestCase $this */
    $user = usernameChangeUser('valid_user');

    $response = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'inv@lid',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['username' => 'The username is not valid.']);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('valid_user');
});

it('answers the same 422 and the same body for a username used by another user and for one reserved by another user', function () {
    /** @var TestCase $this */
    $other = usernameChangeUser('other_user');
    $user = usernameChangeUser('my_user');

    UsernameReservation::query()->create([
        'username' => 'reserved_name',
        'reserved_by_user_id' => (string) $other->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    $takenResponse = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'other_user',
        ]);

    $reservedResponse = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'reserved_name',
        ]);

    $takenResponse->assertStatus(422)
        ->assertJsonValidationErrors(['username' => 'The username has already been taken.']);

    $reservedResponse->assertStatus(422)
        ->assertJsonValidationErrors(['username' => 'The username has already been taken.']);

    expect($takenResponse->status())->toBe($reservedResponse->status())
        ->and($takenResponse->json())->toBe($reservedResponse->json());

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('my_user');
});

it('answers 422 inside the cooldown', function () {
    /** @var TestCase $this */
    $user = usernameChangeUser('initial_user');

    $firstResponse = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'second_user',
        ]);

    $firstResponse->assertOk();

    $secondResponse = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'third_user',
        ]);

    $secondResponse->assertStatus(422)
        ->assertJsonValidationErrors(['username' => 'You can change your username again later.']);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('second_user');
});

it('lets the user reclaim their own reserved username', function () {
    /** @var TestCase $this */
    $user = usernameChangeUser('other_username');

    UsernameReservation::query()->create([
        'username' => 'wanted_name',
        'reserved_by_user_id' => (string) $user->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    $response = $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), [
            'username' => 'wanted_name',
        ]);

    $response->assertOk()
        ->assertExactJson(['username' => 'wanted_name']);

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('wanted_name');
});

it('throttles the route to the configured username change limit', function () {
    /** @var TestCase $this */
    $user = usernameChangeUser();

    config()->set('identity.rate_limits.username_change', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), ['username' => 'attempt_one'])
        ->assertOk();

    $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), ['username' => 'attempt_two'])
        ->assertStatus(422);

    $this->actingAs($user)
        ->withSession(usernameChangeConfirmedSession())
        ->putJson(ApiPath::of('/identity/username'), ['username' => 'attempt_three'])
        ->assertStatus(429);
});

it('applies authentication, confirmation and the username change limiter in that order', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.username.update') ?? throw new RuntimeException('Route missing.');
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $confirmMiddleware = app(ApiRoutes::class)->confirmation();
    $limiterName = (string) config('identity.limiters.username_change');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey($confirmMiddleware)
        ->and($positions)->toHaveKey("throttle:{$limiterName}")
        ->and($positions[$authMiddleware])->toBeLessThan($positions[$confirmMiddleware])
        ->and($positions[$confirmMiddleware])->toBeLessThan($positions["throttle:{$limiterName}"])
        ->and(RateLimiter::limiter($limiterName))->not->toBeNull();
});
