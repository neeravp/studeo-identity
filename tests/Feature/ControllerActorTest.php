<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route;

function actorGuardActionReflection(Route $route): ReflectionFunctionAbstract
{
    $uses = $route->getAction('uses');

    if ($uses instanceof Closure) {
        return new ReflectionFunction($uses);
    }

    [$class, $method] = array_pad(explode('@', (string) $uses, 2), 2, '__invoke');

    return new ReflectionMethod($class, $method);
}

function actorGuardTakesAnActor(Route $route): bool
{
    $reflection = actorGuardActionReflection($route);

    foreach ($reflection->getParameters() as $parameter) {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && $type->getName() === Authenticatable::class) {
            return true;
        }
    }

    return false;
}

function actorGuardHasAuthMiddleware(Route $route): bool
{
    foreach ($route->gatherMiddleware() as $middleware) {
        if (is_string($middleware) && str_starts_with($middleware, 'auth')) {
            return true;
        }
    }

    return false;
}

/**
 * @return list<Route>
 */
function actorGuardActorRoutes(): array
{
    $routes = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (actorGuardTakesAnActor($route)) {
            $routes[] = $route;
        }
    }

    return $routes;
}

/**
 * @return list<string>
 */
function actorGuardUnprotectedUris(): array
{
    $uris = [];

    foreach (actorGuardActorRoutes() as $route) {
        if (! actorGuardHasAuthMiddleware($route)) {
            $uris[] = $route->uri();
        }
    }

    return $uris;
}

it('gives every route whose controller takes the signed-in user the authentication middleware', function () {
    expect(actorGuardActorRoutes())->not->toBeEmpty()
        ->and(actorGuardUnprotectedUris())->toBe([]);
});

it('finds a route that takes the signed-in user and has no authentication middleware', function () {
    app('router')->get('/actor-guard-probe', fn (Authenticatable $actor): string => 'probe');
    app('router')->get('/actor-guard-probe-protected', fn (Authenticatable $actor): string => 'probe')->middleware('auth');

    expect(actorGuardUnprotectedUris())->toContain('actor-guard-probe')
        ->and(actorGuardUnprotectedUris())->not->toContain('actor-guard-probe-protected');
});
