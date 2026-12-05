<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Closure;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The name of the route that a restricted account is judged by. It is the name of the route of the request, unless a frontend has registered a
 * resolver (`Identity::resolveRestrictedRouteUsing`): a request that does not name the page it belongs to (a Livewire update goes to one route of
 * Livewire, whatever the page) can then be judged as the page it came from. A resolver that has no answer returns null and the route of the request
 * counts.
 */
final class RequestRoute
{
    /** @var (Closure(Request): ?string)|null */
    private static ?Closure $resolver = null;

    /**
     * @param  Closure(Request): ?string  $resolver
     */
    public static function resolveUsing(Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function flush(): void
    {
        self::$resolver = null;
    }

    public function nameOf(Request $request): ?string
    {
        if (self::$resolver !== null) {
            $name = (self::$resolver)($request);

            if ($name !== null && ! is_string($name)) {
                throw new RuntimeException('The resolver of the restricted route must give a route name or null.');
            }

            if ($name !== null) {
                return $name;
            }
        }

        return $request->route()?->getName();
    }
}
