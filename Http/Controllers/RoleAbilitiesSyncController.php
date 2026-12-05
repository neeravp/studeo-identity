<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Actions\SyncRoleAbilitiesAction;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Http\Requests\SyncRoleAbilitiesRequest;
use Studeo\Identity\Models\Role;

final class RoleAbilitiesSyncController
{
    public function __invoke(
        SyncRoleAbilitiesRequest $request,
        Authenticatable $actor,
        string $role,
        SyncRoleAbilitiesAction $syncAbilities,
        ShowRoleAction $showRole,
    ): JsonResponse {
        $roleModel = Role::query()->forSlug($role)->firstOrFail();

        $this->performSync($actor, $roleModel, $request, $syncAbilities);

        $freshRole = Role::query()->forSlug($role)->firstOrFail();
        $data = $showRole($actor, $freshRole);

        return response()->json($data, 200);
    }

    private function performSync(
        Authenticatable $actor,
        Role $role,
        SyncRoleAbilitiesRequest $request,
        SyncRoleAbilitiesAction $syncAbilities,
    ): void {
        try {
            $syncAbilities($actor, $role, $request->abilities());
        } catch (OwnerRoleDefinitionException $e) {
            abort(403, $e->getMessage());
        } catch (AbilityNotMappableException $e) {
            throw ValidationException::withMessages([
                'abilities' => [$e->getMessage()],
            ]);
        }
    }
}
