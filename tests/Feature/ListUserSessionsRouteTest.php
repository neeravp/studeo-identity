<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Studeo\Identity\Actions\ListUserSessionsAction;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;
use Studeo\Identity\Http\Controllers\ListUserSessionsController;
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
function listUserSessionsRouteCreateUser(array $attributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create($attributes);

    return $user;
}

function listUserSessionsRouteInsertSession(
    string $sessionId,
    HostUser $user,
    ?string $ipAddress = '127.0.0.1',
    ?string $userAgent = 'ListUserSessionsRouteTest',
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

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->getJson(ApiPath::of('/identity/sessions'))->assertUnauthorized();
});

it('answers 200 with the sessions of the signed-in user newest first in snake_case', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsRouteCreateUser();
        $now = time();

        listUserSessionsRouteInsertSession('session_alpha', $user, '192.168.1.1', 'Agent A', $now - 100);
        listUserSessionsRouteInsertSession('session_beta', $user, '192.168.1.2', 'Agent B', $now);

        $response = $this->actingAs($user)->getJson(ApiPath::of('/identity/sessions'));

        $response->assertOk();

        /** @var list<array<string, mixed>> $data */
        $data = $response->json();

        expect($data)->toHaveCount(2)
            ->and(array_keys($data[0]))->toBe(['id', 'ip_address', 'user_agent', 'label', 'last_activity', 'is_current_device'])
            ->and(array_keys($data[1]))->toBe(['id', 'ip_address', 'user_agent', 'label', 'last_activity', 'is_current_device'])
            ->and($data[0]['id'])->toBe(hash('sha256', 'session_beta'))
            ->and($data[1]['id'])->toBe(hash('sha256', 'session_alpha'));

        $content = (string) $response->getContent();
        expect($content)->not->toContain('session_alpha')
            ->and($content)->not->toContain('session_beta');
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('marks the session of the request as the current device', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsRouteCreateUser();
        $sessionId = Str::random(40);
        $otherSessionId = Str::random(40);

        listUserSessionsRouteInsertSession($sessionId, $user, '127.0.0.1', 'Current Agent', time());
        listUserSessionsRouteInsertSession($otherSessionId, $user, '127.0.0.1', 'Other Agent', time() - 50);

        $request = Request::create(ApiPath::of('/identity/sessions'), 'GET');
        $store = app('session')->driver();
        $store->setId($sessionId);
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $user);

        $response = app(ListUserSessionsController::class)($request, app(ListUserSessionsAction::class));

        /** @var list<array<string, mixed>> $data */
        $data = $response->getData(true);

        expect($data)->toHaveCount(2);

        $currentItems = array_values(array_filter($data, fn (array $item): bool => $item['is_current_device'] === true));
        $otherItems = array_values(array_filter($data, fn (array $item): bool => $item['is_current_device'] === false));

        expect($currentItems)->toHaveCount(1)
            ->and($otherItems)->toHaveCount(1)
            ->and($currentItems[0]['id'])->toBe(hash('sha256', $sessionId))
            ->and($otherItems[0]['id'])->toBe(hash('sha256', $otherSessionId));
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('never takes the user from the request', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $signedInUser = listUserSessionsRouteCreateUser();
        $otherUser = listUserSessionsRouteCreateUser();

        listUserSessionsRouteInsertSession('session_signed_in', $signedInUser);
        listUserSessionsRouteInsertSession('session_other_user', $otherUser);

        $response = $this->actingAs($signedInUser)->getJson(
            ApiPath::of('/identity/sessions?user=').$otherUser->getKey()
        );

        $response->assertOk();

        /** @var list<array<string, mixed>> $data */
        $data = $response->json();

        expect($data)->toHaveCount(1)
            ->and($data[0]['id'])->toBe(hash('sha256', 'session_signed_in'));
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('answers 501 with the message of the named exception on a driver other than database', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'array');

    try {
        $user = listUserSessionsRouteCreateUser();

        $response = $this->actingAs($user)->getJson(ApiPath::of('/identity/sessions'));

        $expectedMessage = (new UnsupportedSessionDriverException)->getMessage();

        $response->assertStatus(501);
        expect($response->json('message'))->toBe($expectedMessage);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('throttles the route to the configured account update limit', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsRouteCreateUser();

        config()->set('identity.rate_limits.account_update', [
            'attempts' => 2,
            'decay_seconds' => 600,
        ]);

        $this->actingAs($user)->getJson(ApiPath::of('/identity/sessions'))->assertStatus(200);
        $this->actingAs($user)->getJson(ApiPath::of('/identity/sessions'))->assertStatus(200);
        $this->actingAs($user)->getJson(ApiPath::of('/identity/sessions'))->assertStatus(429);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('applies authentication and the account update limiter and no confirmation', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.sessions.index') ?? throw new RuntimeException('Route missing.');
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
