<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Studeo\Identity\Models\RoleHierarchy;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only the holder of the owner role through; a Global Admin, who passes `identity.admin`, does not pass this.
 */
final class EnsureUserIsOwner
{
    public function __construct(
        private RoleHierarchy $hierarchy,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        if (! $this->hierarchy->isOwner($user)) {
            abort(403);
        }

        return $next($request);
    }
}
