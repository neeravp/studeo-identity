<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\RevokeRoleAction;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Support\UserKey;

final class RevokeUserRoleController
{
    public function __invoke(
        Authenticatable $actor,
        string $user,
        string $role,
        RevokeRoleAction $action,
    ): Response {
        $this->performRevocation($action, $actor, UserKey::findOrFail($user), $role);

        return response()->noContent();
    }

    private function performRevocation(
        RevokeRoleAction $action,
        Authenticatable $actor,
        Model $target,
        string $role,
    ): void {
        try {
            $action($actor, $target, $role);
        } catch (AuthorizationException|RoleNotFoundException) {
            abort(403);
        }
    }
}
