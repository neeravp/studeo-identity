<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Studeo\Identity\Actions\LogoutOtherSessionsAction;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;
use Studeo\Identity\Http\Controllers\LogoutOtherSessionsController;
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
function logoutOtherSessionsRouteCreateUser(array $attributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create($attributes);

    return $user;
}

function logoutOtherSessionsRouteInsertSession(
    string $sessionId,
    HostUser $user,
    ?string $ipAddress = '127.0.0.1',
    ?string $userAgent = 'LogoutOtherSessionsRouteTest',
    ?int $lastActivity = null,
): void {
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => $ipAddress,
        'user_agent' => $userAgent,
        'payload' => 'payload-data',
        'last_activity' => $lastActivity ?? time(),
    ]);
}

/**
 * @return array{'auth.password_confirmed_at': int}
 */
function logoutOtherSessionsRouteConfirmedSession(): array
{
    return ['auth.password_confirmed_at' => now()->unix()];
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->postJson(ApiPath::of('/identity/sessions/logout-others'))->assertUnauthorized();
});

it('requires recent confirmation and answers 423 without it', function (string $confirmationState) {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsRouteCreateUser();
        $timeout = (int) config('identity.confirmation_timeout', 900);

        logoutOtherSessionsRouteInsertSession('session_user_1', $user);

        $session = match ($confirmationState) {
            'missing' => [],
            'expired' => ['auth.password_confirmed_at' => now()->unix() - ($timeout + 60)],
            default => [],
        };

        $response = $this->actingAs($user)
            ->withSession($session)
            ->postJson(ApiPath::of('/identity/sessions/logout-others'));

        $response->assertStatus(423);

        expect(DB::table('sessions')->where('id', 'session_user_1')->exists())->toBeTrue();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
})->with([
    'missing' => 'missing',
    'expired' => 'expired',
]);

it('answers 204 and ends the sessions of the signed-in user and keeps those of other users', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsRouteCreateUser();
        $otherUser = logoutOtherSessionsRouteCreateUser();

        logoutOtherSessionsRouteInsertSession('session_user_1', $user);
        logoutOtherSessionsRouteInsertSession('session_user_2', $user);
        logoutOtherSessionsRouteInsertSession('session_other_user', $otherUser);

        $response = $this->actingAs($user)
            ->withSession(logoutOtherSessionsRouteConfirmedSession())
            ->postJson(ApiPath::of('/identity/sessions/logout-others'));

        $response->assertNoContent();

        $remainingInserted = DB::table('sessions')->whereIn('id', ['session_user_1', 'session_user_2'])->count();
        expect($remainingInserted)->toBe(0)
            ->and(DB::table('sessions')->where('id', 'session_other_user')->exists())->toBeTrue();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('keeps the session of the request', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsRouteCreateUser();
        $currentSessionId = Str::random(40);
        $otherSessionId = Str::random(40);

        logoutOtherSessionsRouteInsertSession($currentSessionId, $user);
        logoutOtherSessionsRouteInsertSession($otherSessionId, $user);

        $request = Request::create(ApiPath::of('/identity/sessions/logout-others'), 'POST');
        $store = app('session')->driver();
        $store->setId($currentSessionId);
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);

        $response = app(LogoutOtherSessionsController::class)($request, app(LogoutOtherSessionsAction::class));

        expect($response->getStatusCode())->toBe(204);

        $remaining = DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all();
        expect($remaining)->toBe([$currentSessionId]);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('answers 501 with the message of the named exception on a driver other than database', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'array');

    try {
        $user = logoutOtherSessionsRouteCreateUser();

        $response = $this->actingAs($user)
            ->withSession(logoutOtherSessionsRouteConfirmedSession())
            ->postJson(ApiPath::of('/identity/sessions/logout-others'));

        $expectedMessage = (new UnsupportedSessionDriverException)->getMessage();

        $response->assertStatus(501);
        expect($response->json('message'))->toBe($expectedMessage);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('throttles the route to the configured sensitive limit', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsRouteCreateUser();

        config()->set('identity.rate_limits.sensitive', [
            'attempts' => 2,
            'decay_seconds' => 600,
        ]);

        $this->actingAs($user)
            ->withSession(logoutOtherSessionsRouteConfirmedSession())
            ->postJson(ApiPath::of('/identity/sessions/logout-others'))
            ->assertNoContent();

        $this->actingAs($user)
            ->withSession(logoutOtherSessionsRouteConfirmedSession())
            ->postJson(ApiPath::of('/identity/sessions/logout-others'))
            ->assertNoContent();

        $this->actingAs($user)
            ->withSession(logoutOtherSessionsRouteConfirmedSession())
            ->postJson(ApiPath::of('/identity/sessions/logout-others'))
            ->assertStatus(429);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('applies authentication then confirmation then the sensitive limiter', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.sessions.destroy-others') ?? throw new RuntimeException('Route missing.');
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $confirmMiddleware = app(ApiRoutes::class)->confirmation();
    $limiterName = (string) config('identity.limiters.sensitive');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey($confirmMiddleware)
        ->and($positions)->toHaveKey("throttle:{$limiterName}")
        ->and($positions[$authMiddleware])->toBeLessThan($positions[$confirmMiddleware])
        ->and($positions[$confirmMiddleware])->toBeLessThan($positions["throttle:{$limiterName}"])
        ->and(RateLimiter::limiter($limiterName))->not->toBeNull();
});
