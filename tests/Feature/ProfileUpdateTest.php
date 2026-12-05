<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Actions\UpdateProfileAction;
use Studeo\Identity\Data\UpdateProfileInput;
use Studeo\Identity\Events\UserProfileUpdated;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function profileUpdateUser(bool $withProfile = true, bool $suspended = false): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'prof_user_'.$user->getKey().'_'.uniqid(),
            'suspended_at' => $suspended ? now() : null,
        ]);
    }

    return $user;
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->patchJson(ApiPath::of('/identity/profile'), ['bio' => 'Guest bio'])
        ->assertUnauthorized();
});

it('sets the three fields and answers 204', function () {
    /** @var TestCase $this */
    $user = profileUpdateUser();

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => 'Updated bio description',
        'phone' => '+1 (555) 234-5678',
        'timezone' => 'Europe/London',
    ]);

    $response->assertNoContent();

    $profile = $user->profile?->refresh();
    assert($profile !== null);

    expect($profile->bio)->toBe('Updated bio description')
        ->and($profile->phone)->toBe('+1 (555) 234-5678')
        ->and($profile->timezone)->toBe('Europe/London');

    $lockQueries = array_filter($queries, fn (string $sql): bool => str_contains(strtolower($sql), 'for update'));
    expect($lockQueries)->not->toBeEmpty();
});

it('takes no avatar from the body: the picture changes only through the routes of the avatar', function () {
    /** @var TestCase $this */
    Event::fake([UserProfileUpdated::class]);
    $user = profileUpdateUser();
    $profile = $user->profile;
    assert($profile !== null);
    $profile->forceFill(['avatar' => 'https://example.com/mine.png'])->save();

    $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => 'A new bio',
        'avatar' => 'https://example.com/other.png',
        'avatar_url' => 'https://example.com/another.png',
    ])->assertNoContent();

    $profile->refresh();
    expect($profile->bio)->toBe('A new bio')
        ->and($profile->avatar)->toBe('https://example.com/mine.png');
    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->changedFields === ['bio']);
});

it('clears a field sent as null and leaves the fields that are absent', function () {
    /** @var TestCase $this */
    $user = profileUpdateUser();
    $profile = $user->profile;
    assert($profile !== null);

    $profile->update([
        'bio' => 'Initial bio',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/avatar.jpg',
        'timezone' => 'UTC',
    ]);

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => null,
        'phone' => '+1987654321',
    ]);

    $response->assertNoContent();

    $profile->refresh();

    expect($profile->bio)->toBeNull()
        ->and($profile->phone)->toBe('+1987654321')
        ->and($profile->avatar)->toBe('https://example.com/avatar.jpg')
        ->and($profile->timezone)->toBe('UTC');
});

it('changes nothing, dispatches no event and answers 204 for an empty body', function () {
    /** @var TestCase $this */
    Event::fake([UserProfileUpdated::class]);

    $user = profileUpdateUser();
    $profile = $user->profile;
    assert($profile !== null);

    $profile->update([
        'bio' => 'Original bio',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/photo.png',
        'timezone' => 'UTC',
    ]);

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), []);

    $response->assertNoContent();

    Event::assertNotDispatched(UserProfileUpdated::class);

    $profile->refresh();
    expect($profile->bio)->toBe('Original bio')
        ->and($profile->phone)->toBe('+1234567890')
        ->and($profile->avatar)->toBe('https://example.com/photo.png')
        ->and($profile->timezone)->toBe('UTC');
});

it('answers 422 under the field for an invalid value and changes nothing', function (array $payload, string $errorField) {
    /** @var TestCase $this */
    $user = profileUpdateUser();
    $profile = $user->profile;
    assert($profile !== null);

    $profile->update([
        'bio' => 'Safe bio',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/safe.png',
        'timezone' => 'UTC',
    ]);

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors([$errorField]);

    $profile->refresh();
    expect($profile->bio)->toBe('Safe bio')
        ->and($profile->phone)->toBe('+1234567890')
        ->and($profile->avatar)->toBe('https://example.com/safe.png')
        ->and($profile->timezone)->toBe('UTC');
})->with([
    'a bio over the bound' => [['bio' => str_repeat('a', 1001)], 'bio'],
    'a phone over the bound' => [['phone' => str_repeat('1', 31)], 'phone'],
    'a phone with letters' => [['phone' => '+1234abc567'], 'phone'],
    'a timezone that does not exist' => [['timezone' => 'Atlantis/Nonexistent'], 'timezone'],
    'a non-string bio' => [['bio' => 12345], 'bio'],
]);

it('ignores name, email, username and roles in the body', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'name' => 'Original Name',
        'email' => 'original@example.com',
    ]);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'original_username',
        'bio' => 'Old bio',
    ]);

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'name' => 'Hacked Name',
        'email' => 'hacked@example.com',
        'username' => 'hacked_username',
        'roles' => ['admin'],
        'bio' => 'Legit updated bio',
    ]);

    $response->assertNoContent();

    $user->refresh();
    $profile = $user->profile?->refresh();
    assert($profile !== null);

    expect($user->name)->toBe('Original Name')
        ->and($user->email)->toBe('original@example.com')
        ->and($profile->username)->toBe('original_username')
        ->and($user->hasRole('admin'))->toBeFalse()
        ->and($profile->bio)->toBe('Legit updated bio');
});

it('dispatches UserProfileUpdated with the changed fields only and none when the values are the same', function () {
    /** @var TestCase $this */
    Event::fake([UserProfileUpdated::class]);

    $user = profileUpdateUser();
    $profile = $user->profile;
    assert($profile !== null);

    $profile->update([
        'bio' => 'Existing bio',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/avatar.png',
        'timezone' => 'UTC',
    ]);

    $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => 'Existing bio',
        'phone' => '+1234567890',
    ])->assertNoContent();

    Event::assertNotDispatched(UserProfileUpdated::class);

    $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => 'New distinct bio',
        'phone' => '+1234567890',
    ])->assertNoContent();

    Event::assertDispatched(UserProfileUpdated::class, function (UserProfileUpdated $event) use ($user) {
        return $event->userId === $user->getKey()
            && $event->changedFields === ['bio'];
    });
});

it('creates the missing profile row for a user who has none and applies the fields', function () {
    /** @var TestCase $this */
    $user = profileUpdateUser(withProfile: false);

    expect($user->profile)->toBeNull();

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => 'Brand new profile bio',
        'timezone' => 'UTC',
    ]);

    $response->assertNoContent();

    $profile = UserProfile::query()->forUser($user)->first();
    assert($profile !== null);

    expect($profile->bio)->toBe('Brand new profile bio')
        ->and($profile->timezone)->toBe('UTC')
        ->and($profile->username)->not->toBeEmpty();
});

it('refuses a suspended user and changes nothing', function () {
    /** @var TestCase $this */
    $user = profileUpdateUser(suspended: true);

    $response = $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), [
        'bio' => 'Attempted bio by suspended user',
    ]);

    $response->assertForbidden();

    $profile = $user->profile?->refresh();
    assert($profile !== null);
    expect($profile->bio)->toBeNull();
});

it('refuses another user as the target of the Action', function () {
    $actor = profileUpdateUser();
    $target = profileUpdateUser();

    $action = app(UpdateProfileAction::class);
    $caught = null;

    try {
        $action($actor, $target, UpdateProfileInput::fromValidated(['bio' => 'Updated bio']));
    } catch (AuthorizationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AuthorizationException::class);
});

it('throttles the route to the configured account update limit', function () {
    /** @var TestCase $this */
    $user = profileUpdateUser();

    config()->set('identity.rate_limits.account_update', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), ['bio' => 'Attempt 1'])->assertStatus(204);
    $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), ['bio' => 'Attempt 2'])->assertStatus(204);
    $this->actingAs($user)->patchJson(ApiPath::of('/identity/profile'), ['bio' => 'Attempt 3'])->assertStatus(429);
});

it('applies authentication and the account update limiter and no confirmation', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.profile.update') ?? throw new RuntimeException('Route missing.');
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
