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
function ownerRoutePathsNames(Closure $filter): array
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

it('puts every route named identity.owner under the path identity/owner, and only the handover is there', function () {
    $named = fn (Route $route): bool => str_starts_with((string) $route->getName(), 'identity.owner.');

    expect(ownerRoutePathsNames($named))->toBe(['identity.owner.handover'])
        ->and(ownerRoutePathsNames(fn (Route $route): bool => $named($route) && ! str_starts_with($route->uri(), ApiPath::uri('identity/owner/'))))->toBe([]);
});

it('names every route under the path identity/owner as identity.owner', function () {
    $under = fn (Route $route): bool => str_starts_with($route->uri(), ApiPath::uri('identity/owner/'));

    expect(ownerRoutePathsNames($under))->not->toBeEmpty()
        ->and(ownerRoutePathsNames(fn (Route $route): bool => $under($route) && ! str_starts_with((string) $route->getName(), 'identity.owner.')))->toBe([]);
});

it('requires the owner, and not the administrator middleware, on every route under the path identity/owner', function () {
    $under = fn (Route $route): bool => str_starts_with($route->uri(), ApiPath::uri('identity/owner/'));

    expect(ownerRoutePathsNames($under))->not->toBeEmpty()
        ->and(ownerRoutePathsNames(fn (Route $route): bool => $under($route) && ! in_array('identity.owner', $route->gatherMiddleware(), true)))->toBe([])
        ->and(ownerRoutePathsNames(fn (Route $route): bool => $under($route) && in_array('identity.admin', $route->gatherMiddleware(), true)))->toBe([]);
});

it('leaves no route of the owner under the path identity/admin', function () {
    expect(ownerRoutePathsNames(fn (Route $route): bool => str_starts_with($route->uri(), ApiPath::uri('identity/admin/handover'))))->toBe([]);
});
