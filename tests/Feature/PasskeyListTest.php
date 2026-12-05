<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

it('lists the passkeys of the signed-in user as passkey data in creation order', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $newerCreatedAt = now()->subHour();
    $newerLastUsed = now()->subMinutes(30);
    $newerUpdatedAt = now()->subMinutes(15);

    $olderCreatedAt = now()->subDays(2);
    $olderUpdatedAt = now()->subDay();

    // Create the newer passkey first
    $newer = $user->passkeys()->create([
        'name' => 'Newer Key',
        'credential_id' => 'cred-newer',
        'credential' => ['key' => 'newer-data'],
    ]);

    // Create the older passkey second
    $older = $user->passkeys()->create([
        'name' => 'Older Key',
        'credential_id' => 'cred-older',
        'credential' => ['key' => 'older-data'],
    ]);

    DB::table('passkeys')->where('id', $newer->id)->update([
        'created_at' => $newerCreatedAt,
        'last_used_at' => $newerLastUsed,
        'updated_at' => $newerUpdatedAt,
    ]);

    DB::table('passkeys')->where('id', $older->id)->update([
        'created_at' => $olderCreatedAt,
        'last_used_at' => null,
        'updated_at' => $olderUpdatedAt,
    ]);

    $newer->refresh();
    $older->refresh();

    $response = $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
    $json = $response->json();

    expect($json)->toHaveCount(2)
        ->and(is_string($json[0]['id']))->toBeTrue()
        ->and($json[0]['id'])->toBe((string) $older->id)
        ->and($json[0]['name'])->toBe('Older Key')
        ->and($json[0]['created_at'])->toBe($older->created_at?->toIso8601String())
        ->and($json[0]['last_used_at'])->toBeNull()
        ->and(array_keys($json[0]))->toBe(['id', 'name', 'created_at', 'last_used_at'])
        ->and(is_string($json[1]['id']))->toBeTrue()
        ->and($json[1]['id'])->toBe((string) $newer->id)
        ->and($json[1]['name'])->toBe('Newer Key')
        ->and($json[1]['created_at'])->toBe($newer->created_at?->toIso8601String())
        ->and($json[1]['last_used_at'])->toBe($newerLastUsed->toIso8601String())
        ->and(array_keys($json[1]))->toBe(['id', 'name', 'created_at', 'last_used_at']);
});

it('lists only the passkeys of the signed-in user', function () {
    /** @var TestCase $this */
    $userA = HostUser::factory()->create();
    $userB = HostUser::factory()->create();

    $userA->passkeys()->create([
        'name' => 'Key A',
        'credential_id' => 'cred-a',
        'credential' => ['data' => 1],
    ]);
    $userB->passkeys()->create([
        'name' => 'Key B',
        'credential_id' => 'cred-b',
        'credential' => ['data' => 2],
    ]);

    $response = $this->actingAs($userA)->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
    $json = $response->json();

    expect($json)->toHaveCount(1)
        ->and($json[0]['name'])->toBe('Key A');
});

it('exposes no credential material in the passkey list', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $user->passkeys()->create([
        'name' => 'My Work Key',
        'credential_id' => 'secret-credential-id-999',
        'credential' => ['secret_key' => 'secret_val'],
    ]);

    $response = $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
    $content = (string) $response->getContent();

    expect($content)->not->toContain('secret-credential-id-999')
        ->and(str_contains(strtolower($content), 'credential'))->toBeFalse()
        ->and(str_contains(strtolower($content), 'authenticator'))->toBeFalse();
});

it('answers an empty array when the user has no passkey', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertOk();

    expect($response->json())->toBe([]);
});

it('rejects a guest from the passkey list with a 401 status code', function () {
    /** @var TestCase $this */
    $this->getJson(ApiPath::of('/identity/passkeys'))->assertUnauthorized();
});

it('lists passkeys without recent confirmation', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
});

it('throttles the passkey list to the configured account update limit', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    config()->set('identity.rate_limits.account_update', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertStatus(200);
    $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertStatus(200);
    $this->actingAs($user)->getJson(ApiPath::of('/identity/passkeys'))->assertStatus(429);
});

it('applies authentication and then the account update limiter to the passkey list, and no confirmation', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.passkeys.index') ?? throw new RuntimeException('Route missing.');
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
