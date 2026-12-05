<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\AssignRoleAction;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Support\UserKey;

final class AssignUserRoleController
{
    public function __invoke(
        Authenticatable $actor,
        string $user,
        string $role,
        AssignRoleAction $action,
    ): Response {
        $this->performAssignment($action, $actor, UserKey::findOrFail($user), $role);

        return response()->noContent();
    }

    private function performAssignment(
        AssignRoleAction $action,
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
