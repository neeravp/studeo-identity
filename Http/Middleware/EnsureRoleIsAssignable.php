<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ListAssignableRolesAction;
use Studeo\Identity\Support\Slug;
use Symfony\Component\HttpFoundation\Response;

final class EnsureRoleIsAssignable
{
    public function __construct(
        private ListAssignableRolesAction $listAssignableRoles,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user() ?? throw new AuthenticationException;

        if (! $this->isAssignable($actor, $request->route('role'))) {
            abort(403);
        }

        return $next($request);
    }

    private function isAssignable(Authenticatable $actor, mixed $role): bool
    {
        return is_string($role) && in_array(Slug::normalize($role), $this->assignableSlugs($actor), true);
    }

    /**
     * @return array<int, mixed>
     */
    private function assignableSlugs(Authenticatable $actor): array
    {
        return collect(($this->listAssignableRoles)($actor))->pluck('slug')->all();
    }
}
