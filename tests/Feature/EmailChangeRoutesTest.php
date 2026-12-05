<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Studeo\Identity\Actions\DiscardEmailChangeAction;
use Studeo\Identity\Http\Controllers\DiscardEmailChangeController;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
    routeTestLiftRateLimits();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function routeTestChange(HostUser $user, array $attributes = []): PendingEmailChange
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

function routeTestLiftRateLimits(): void
{
    foreach (array_keys((array) config('identity.rate_limits')) as $limiter) {
        config()->set("identity.rate_limits.{$limiter}.attempts", 1000);
    }
}

it('confirms the change through a signed link and answers 204', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = routeTestChange($user);

    $signedUrl = URL::temporarySignedRoute(
        'identity.email-change.confirm',
        now()->addMinutes(60),
        ['change' => $change->getKey()],
    );

    $response = $this->actingAs($user)->getJson($signedUrl);

    $response->assertNoContent();
    expect($change->refresh()->confirmed_at)->not->toBeNull();
});

it('answers a browser request with a redirect to the configured home', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = routeTestChange($user);

    $signedUrl = URL::temporarySignedRoute(
        'identity.email-change.confirm',
        now()->addMinutes(60),
        ['change' => $change->getKey()],
    );

    $response = $this->actingAs($user)->get($signedUrl);

    $response->assertRedirect((string) config('fortify.home'));
});

it('refuses an unsigned link with 403 and leaves the row unconfirmed', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = routeTestChange($user);

    $url = route('identity.email-change.confirm', ['change' => $change->getKey()]);

    $response = $this->actingAs($user)->getJson($url);

    $response->assertForbidden();
    expect($change->refresh()->confirmed_at)->toBeNull();
});

it('answers 404 for the change of another user and leaves that row unconfirmed', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $change = routeTestChange($other);

    $signedUrl = URL::temporarySignedRoute(
        'identity.email-change.confirm',
        now()->addMinutes(60),
        ['change' => $change->getKey()],
    );

    $response = $this->actingAs($user)->getJson($signedUrl);

    $response->assertNotFound();
    expect($change->refresh()->confirmed_at)->toBeNull();
});

it('answers 404 for a change id that is not digits', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)->getJson('/identity/email-change/abc/confirm');

    $response->assertNotFound();
});

it('discards the pending change through DELETE /identity/email-change with a recent password confirmation and answers 204', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = routeTestChange($user);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/email-change'));

    $response->assertNoContent();
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse();
});

it('refuses the discard without a recent confirmation with 423 and leaves the row', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = routeTestChange($user);

    $response = $this->actingAs($user)
        ->deleteJson(ApiPath::of('/identity/email-change'));

    $response->assertStatus(423);
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeTrue();
});

it('answers 404 to a discard when nothing is pending', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/email-change'));

    $response->assertNotFound();
});

it('keeps the session of the request when it discards', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        /** @var HostUser $user */
        $user = HostUser::factory()->create();
        routeTestChange($user);

        $currentSessionId = Str::random(40);
        $otherSessionId = Str::random(40);

        DB::table('sessions')->insert([
            [
                'id' => $currentSessionId,
                'user_id' => $user->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'EmailChangeRoutesTest',
                'payload' => 'payload-data',
                'last_activity' => time(),
            ],
            [
                'id' => $otherSessionId,
                'user_id' => $user->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'EmailChangeRoutesTest',
                'payload' => 'payload-data',
                'last_activity' => time(),
            ],
        ]);

        $request = Request::create(ApiPath::of('/identity/email-change'), 'DELETE');
        $store = app('session')->driver();
        $store->setId($currentSessionId);
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);

        $response = app(DiscardEmailChangeController::class)($request, app(DiscardEmailChangeAction::class));

        expect($response->getStatusCode())->toBe(204);

        $remaining = DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all();
        expect($remaining)->toBe([$currentSessionId]);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});
