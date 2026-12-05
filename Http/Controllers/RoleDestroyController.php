<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\DeleteRoleAction;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Exceptions\RoleInUseException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;

final class RoleDestroyController
{
    public function __invoke(
        Authenticatable $actor,
        string $role,
        DeleteRoleAction $deleteRole,
    ): Response {
        $roleModel = Role::query()->forSlug($role)->firstOrFail();

        $this->performDelete($actor, $roleModel, $deleteRole);

        return response()->noContent(204);
    }

    private function performDelete(
        Authenticatable $actor,
        Role $role,
        DeleteRoleAction $deleteRole,
    ): void {
        try {
            $deleteRole($actor, $role);
        } catch (OwnerRoleDefinitionException $e) {
            abort(403, $e->getMessage());
        } catch (RoleInUseException $e) {
            throw ValidationException::withMessages([
                'role' => [$e->getMessage()],
            ]);
        } catch (RoleNotFoundException) {
            abort(404);
        }
    }
}
