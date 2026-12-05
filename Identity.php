<?php

declare(strict_types=1);

namespace Studeo\Identity;

use Closure;
use Illuminate\Http\Request;
use Studeo\Identity\Support\RequestRoute;
use Studeo\Identity\Support\RouteGroups;

/**
 * The hooks that a frontend package uses to tell Identity what it does not need.
 */
final class Identity
{
    /**
     * Do not register the routes of the groups `credentials`, `account` or `admin`. Call it in the
     * `register` method of a provider: it has no effect, and so it throws, once Identity has
     * registered its routes. The middleware aliases, the suspension check and the session guard
     * stay in place.
     */
    public static function ignoreRoutes(string ...$groups): void
    {
        RouteGroups::ignore(...$groups);
    }

    /**
     * Tell the restriction of an account (a password that must change, a second factor or a verified address that is required) which route a request
     * belongs to. A request that does not name its page (a Livewire update is a post to one route of Livewire, whatever the page) is then judged as the
     * page it came from, so that the screen that a restricted account is sent to can work. The resolver gets the request and gives a route name, or null
     * when it has no answer (the route of the request counts then). Identity trusts the answer: name only a route that the request provably belongs to.
     * Call it in the `register` or `boot` method of a provider; the last call wins.
     *
     * @param  Closure(Request): ?string  $resolver
     */
    public static function resolveRestrictedRouteUsing(Closure $resolver): void
    {
        RequestRoute::resolveUsing($resolver);
    }

    /**
     * Forget what was ignored and the resolver. For tests only.
     */
    public static function flushState(): void
    {
        RouteGroups::flush();
        RequestRoute::flush();
    }
}
