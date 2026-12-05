<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use RuntimeException;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

/**
 * The routes that need a signed-in user, with a URI the test can call for each of them.
 */
final class RouteSweep
{
    /**
     * @return list<Route>
     */
    public static function authRoutes(): array
    {
        return array_values(array_filter(
            app('router')->getRoutes()->getRoutes(),
            fn (Route $route): bool => self::needsSignedInUser($route),
        ));
    }

    public static function uri(Route $route, HostUser $user, Model $passkey): string
    {
        $uri = str_replace(
            ['{user}', '{role}', '{passkey}', '{id}', '{hash}', '{change}'],
            [(string) $user->getKey(), 'editor', (string) $passkey->getKey(), (string) $user->getKey(), 'hash', '1'],
            $route->uri(),
        );

        if (str_contains($uri, '{')) {
            throw new RuntimeException("Route [{$route->getName()}] has a parameter that the test cannot fill: {$route->uri()}");
        }

        return '/'.ltrim($uri, '/');
    }

    private static function needsSignedInUser(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'auth')) {
                return true;
            }
        }

        return false;
    }
}
