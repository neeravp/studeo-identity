<?php

declare(strict_types=1);

use Closure;
use Illuminate\Routing\Route;
use Studeo\Identity\Tests\Support\ApiPath;

/**
 * The names of the registered routes, keyed by name, that satisfy the filter.
 *
 * @param  Closure(Route): bool  $filter
 * @return list<string>
 */
function adminRoutePathsNames(Closure $filter): array
{
    $names = [];

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if ($filter($route)) {
            $names[] = (string) $route->getName();
        }
    }

    sort($names);

    return $names;
}

it('puts every route named identity.admin under the path identity/admin', function () {
    $named = fn (Route $route): bool => str_starts_with((string) $route->getName(), 'identity.admin.');

    expect(adminRoutePathsNames($named))->not->toBeEmpty()
        ->and(adminRoutePathsNames(fn (Route $route): bool => $named($route) && ! str_starts_with($route->uri(), ApiPath::uri('identity/admin/'))))->toBe([]);
});

it('names every route under the path identity/admin as identity.admin', function () {
    $under = fn (Route $route): bool => str_starts_with($route->uri(), ApiPath::uri('identity/admin/'));

    expect(adminRoutePathsNames($under))->not->toBeEmpty()
        ->and(adminRoutePathsNames(fn (Route $route): bool => $under($route) && ! str_starts_with((string) $route->getName(), 'identity.admin.')))->toBe([]);
});

it('requires the administrator on every route under the path identity/admin', function () {
    $under = fn (Route $route): bool => str_starts_with($route->uri(), ApiPath::uri('identity/admin/'));

    expect(adminRoutePathsNames($under))->not->toBeEmpty()
        ->and(adminRoutePathsNames(fn (Route $route): bool => $under($route) && ! in_array('identity.admin', $route->gatherMiddleware(), true)))->toBe([]);
});
