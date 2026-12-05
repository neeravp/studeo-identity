<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Http\Middleware\AlwaysAnswerJson;
use Studeo\Identity\Http\Middleware\EnsureAccountIsNotRestricted;
use Studeo\Identity\Http\Middleware\EnsureUserIsNotSuspended;
use Studeo\Identity\Tests\Support\ApiPath;

/**
 * @return list<RoutingRoute>
 */
function apiStackRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RoutingRoute $route): bool => str_starts_with($route->uri(), ApiPath::uri('')),
    ));
}

/**
 * @return list<string>
 */
function apiStackMiddleware(RoutingRoute $route): array
{
    return array_values(array_map(
        fn (mixed $middleware): string => is_string($middleware) ? $middleware : $middleware::class,
        app('router')->gatherRouteMiddleware($route),
    ));
}

it('registers every route of Identity that answers JSON under the API prefix, and only those', function () {
    $names = array_map(fn (RoutingRoute $route): ?string => $route->getName(), apiStackRoutes());
    $outside = array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'identity.') && ! str_starts_with($route->uri(), ApiPath::uri('')),
    );

    expect($names)->toHaveCount(30)
        ->and(array_filter($names, fn (?string $name): bool => ! str_starts_with((string) $name, 'identity.')))->toBe([])
        ->and(array_values(array_map(fn (RoutingRoute $route): ?string => $route->getName(), $outside)))->toBe(['identity.email-change.confirm', 'identity.email-change.cancel']);
});

it('puts the API stack on every API route: JSON first, the session check, the suspension check and the restriction check for the guard of the API', function () {
    $guard = (string) config('fortify.guard');
    $missing = [];

    foreach (apiStackRoutes() as $route) {
        $middleware = apiStackMiddleware($route);

        foreach ([AlwaysAnswerJson::class, AuthenticateSession::class, EnsureUserIsNotSuspended::class.':'.$guard, EnsureAccountIsNotRestricted::class.':'.$guard] as $wanted) {
            if (! in_array($wanted, $middleware, true)) {
                $missing[] = "{$route->getName()}: {$wanted}";
            }
        }

        if (($middleware[0] ?? null) !== AlwaysAnswerJson::class) {
            $missing[] = "{$route->getName()}: the answer is not made JSON first";
        }
    }

    expect(apiStackRoutes())->not->toBeEmpty()
        ->and($missing)->toBe([]);
});

it('keeps the API stack off every route that is not an API route', function () {
    $wrong = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), ApiPath::uri(''))) {
            continue;
        }

        if (in_array(AlwaysAnswerJson::class, apiStackMiddleware($route), true)) {
            $wrong[] = (string) $route->getName();
        }
    }

    expect($wrong)->toBe([]);
});

it('confirms the password of an API route through the middleware that answers 423 without a session', function () {
    $wrong = [];

    foreach (apiStackRoutes() as $route) {
        $middleware = $route->gatherMiddleware();
        $web = array_values(array_filter($middleware, fn (mixed $item): bool => is_string($item) && str_starts_with($item, 'password.confirm')));

        if ($web !== []) {
            $wrong[] = (string) $route->getName();
        }
    }

    expect($wrong)->toBe([]);
});
