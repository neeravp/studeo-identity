<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class EnsureUserHasRole
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $this->ensureValidRolesDeclaration($roles);

        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        if (! $this->userHasAnyRole($user, $roles)) {
            abort(403);
        }

        return $next($request);
    }

    /**
     * @param  list<string>  $roles
     */
    private function ensureValidRolesDeclaration(array $roles): void
    {
        if ($this->hasInvalidRoleDeclaration($roles)) {
            throw new InvalidArgumentException(
                'The role middleware requires at least one non-empty role slug. Usage: role:<slug>'
            );
        }
    }

    /**
     * @param  list<string>  $roles
     */
    private function hasInvalidRoleDeclaration(array $roles): bool
    {
        return $roles === [] || in_array('', $roles, true);
    }

    /**
     * @param  list<string>  $roles
     */
    private function userHasAnyRole(mixed $user, array $roles): bool
    {
        return array_any($roles, fn (string $slug): bool => (bool) Gate::forUser($user)->check('identity.has-role', $slug));
    }
}
