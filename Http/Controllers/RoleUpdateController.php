<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Actions\UpdateRoleAction;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Exceptions\UnknownRoleDomainException;
use Studeo\Identity\Http\Requests\UpdateRoleRequest;
use Studeo\Identity\Models\Role;

final class RoleUpdateController
{
    public function __invoke(
        UpdateRoleRequest $request,
        Authenticatable $actor,
        string $role,
        UpdateRoleAction $updateRole,
        ShowRoleAction $showRole,
    ): JsonResponse {
        $roleModel = Role::query()->forSlug($role)->firstOrFail();

        $this->performUpdate($actor, $roleModel, $request, $updateRole);
        $data = $showRole($actor, $roleModel);

        return response()->json($data, 200);
    }

    private function performUpdate(
        Authenticatable $actor,
        Role $role,
        UpdateRoleRequest $request,
        UpdateRoleAction $updateRole,
    ): void {
        try {
            $updateRole($actor, $role, $request->toInput());
        } catch (OwnerRoleDefinitionException $e) {
            abort(403, $e->getMessage());
        } catch (UnknownRoleDomainException|AbilityNotMappableException $e) {
            throw ValidationException::withMessages([
                'domain' => [$e->getMessage()],
            ]);
        }
    }
}
