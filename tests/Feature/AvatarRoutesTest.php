<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\Support\AvatarPictures;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
    Storage::fake('public');
});

function avatarRouteUser(?string $avatar = null): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'avatar_route_'.$user->getKey(),
        'avatar' => $avatar,
    ]);

    return $user;
}

it('answers 401 to a guest on both routes', function () {
    /** @var TestCase $this */
    $this->postJson(ApiPath::of('/identity/profile/avatar'), ['avatar' => AvatarPictures::upload()])->assertUnauthorized();
    $this->deleteJson(ApiPath::of('/identity/profile/avatar'))->assertUnauthorized();
});

it('saves an uploaded picture and answers 204', function () {
    /** @var TestCase $this */
    $user = avatarRouteUser();

    $this->actingAs($user)->post(ApiPath::of('/identity/profile/avatar'), ['avatar' => AvatarPictures::upload(400, 400)], ['Accept' => 'application/json'])
        ->assertNoContent();

    $directory = UserProfile::query()->forUser($user)->value('avatar');
    expect($directory)->toMatch('#^images/[0-9a-z]{26}-64-\d+$#')
        ->and(Storage::disk('public')->exists($directory.'/64.webp'))->toBeTrue();
});

it('answers 422 under avatar when nothing or something that is not a file is sent', function (array $body) {
    /** @var TestCase $this */
    $user = avatarRouteUser();

    $this->actingAs($user)->postJson(ApiPath::of('/identity/profile/avatar'), $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('avatar');
})->with([
    'nothing' => [[]],
    'a string' => [['avatar' => 'https://example.com/a.png']],
]);

it('answers 422 under avatar for a file that is not a picture and changes nothing', function () {
    /** @var TestCase $this */
    $user = avatarRouteUser('https://example.com/old.png');

    $this->actingAs($user)->post(ApiPath::of('/identity/profile/avatar'), ['avatar' => UploadedFile::fake()->createWithContent('a.txt', 'text')], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('avatar');

    expect(UserProfile::query()->forUser($user)->value('avatar'))->toBe('https://example.com/old.png')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('takes the user from the session and never from the request', function () {
    /** @var TestCase $this */
    $user = avatarRouteUser();
    $other = avatarRouteUser();

    $this->actingAs($user)->post(ApiPath::of('/identity/profile/avatar'), ['avatar' => AvatarPictures::upload(), 'user_id' => $other->getKey(), 'user' => $other->getKey()], ['Accept' => 'application/json'])
        ->assertNoContent();

    expect(UserProfile::query()->forUser($user)->value('avatar'))->not->toBeNull()
        ->and(UserProfile::query()->forUser($other)->value('avatar'))->toBeNull();
});

it('removes the avatar and answers 204', function () {
    /** @var TestCase $this */
    Queue::fake();
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $user = avatarRouteUser($directory);

    $this->actingAs($user)->deleteJson(ApiPath::of('/identity/profile/avatar'))->assertNoContent();

    expect(UserProfile::query()->forUser($user)->value('avatar'))->toBeNull();
    Queue::assertPushed(DeleteStoredAvatar::class, 1);
});

it('throttles both routes to the configured account update limit', function () {
    /** @var TestCase $this */
    $user = avatarRouteUser();
    config()->set('identity.rate_limits.account_update', ['attempts' => 2, 'decay_seconds' => 600]);

    $this->actingAs($user)->deleteJson(ApiPath::of('/identity/profile/avatar'))->assertNoContent();
    $this->actingAs($user)->deleteJson(ApiPath::of('/identity/profile/avatar'))->assertNoContent();
    $this->actingAs($user)->deleteJson(ApiPath::of('/identity/profile/avatar'))->assertStatus(429);
});

it('applies authentication and the account update limiter and no confirmation to both routes', function (string $name) {
    $route = Route::getRoutes()->getByName($name) ?? throw new RuntimeException('Route missing.');
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $limiterName = (string) config('identity.limiters.account_update');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey("throttle:{$limiterName}")
        ->and($positions[$authMiddleware])->toBeLessThan($positions["throttle:{$limiterName}"])
        ->and($middleware)->not->toContain(app(ApiRoutes::class)->confirmation())
        ->and(RateLimiter::limiter($limiterName))->not->toBeNull();
})->with(['identity.profile.avatar.update', 'identity.profile.avatar.destroy']);
