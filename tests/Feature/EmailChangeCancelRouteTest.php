<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
    cancelRouteTestLiftRateLimits();

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

function cancelRouteTestLiftRateLimits(): void
{
    foreach (array_keys((array) config('identity.rate_limits')) as $limiter) {
        config()->set("identity.rate_limits.{$limiter}.attempts", 1000);
    }
}

/**
 * @param  array<string, mixed>  $attributes
 */
function cancelRouteTestChange(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => $user->email,
        'requested_at' => now(),
    ], $attributes));

    return $change;
}

it('cancels through a signed link without a session and answers 204', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.test']);
    $change = cancelRouteTestChange($user);

    $url = URL::temporarySignedRoute(
        'identity.email-change.cancel',
        now()->addMinutes(60),
        ['change' => $change->getKey()],
    );

    $response = $this->getJson($url);

    $response->assertNoContent();
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse();
});

it('answers a browser request with a redirect to fortify home', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.test']);
    $change = cancelRouteTestChange($user);

    $url = URL::temporarySignedRoute(
        'identity.email-change.cancel',
        now()->addMinutes(60),
        ['change' => $change->getKey()],
    );

    $response = $this->get($url);

    $response->assertRedirect((string) config('fortify.home'));
});

it('refuses an unsigned link with 403 and leaves the row', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.test']);
    $change = cancelRouteTestChange($user);

    $url = route('identity.email-change.cancel', ['change' => $change->getKey()]);

    $response = $this->getJson($url);

    $response->assertForbidden();
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeTrue();
});

it('refuses an expired signed link with 403 and leaves the row', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.test']);
    $change = cancelRouteTestChange($user);

    $url = URL::temporarySignedRoute(
        'identity.email-change.cancel',
        now()->subMinute(),
        ['change' => $change->getKey()],
    );

    $response = $this->getJson($url);

    $response->assertForbidden();
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeTrue();
});

it('answers 404 to a valid signed link for an unknown change, and the second use of the same link after the cancel answers 404', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.test']);
    $change = cancelRouteTestChange($user);

    $unknownUrl = URL::temporarySignedRoute(
        'identity.email-change.cancel',
        now()->addMinutes(60),
        ['change' => 999999],
    );

    $this->getJson($unknownUrl)->assertNotFound();

    $url = URL::temporarySignedRoute(
        'identity.email-change.cancel',
        now()->addMinutes(60),
        ['change' => $change->getKey()],
    );

    $this->getJson($url)->assertNoContent();
    $this->getJson($url)->assertNotFound();
});

it('answers 404 for a change id that is not digits', function () {
    /** @var TestCase $this */
    $response = $this->getJson('/identity/email-change/abc/cancel');

    $response->assertNotFound();
});

it('keeps the signature check and has no sign-in on the route', function () {
    $route = app('router')->getRoutes()->getByName('identity.email-change.cancel');
    expect($route)->not->toBeNull();
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();

    expect($middleware)->toContain('signed');

    $authMiddleware = array_filter(
        $middleware,
        fn ($m): bool => is_string($m) && str_starts_with($m, 'auth'),
    );
    expect($authMiddleware)->toBe([]);
});
