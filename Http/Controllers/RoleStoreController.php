<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\CreateRoleAction;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Exceptions\UnknownRoleDomainException;
use Studeo\Identity\Http\Requests\StoreRoleRequest;
use Studeo\Identity\Models\Role;

final class RoleStoreController
{
    public function __invoke(
        StoreRoleRequest $request,
        Authenticatable $actor,
        CreateRoleAction $createRole,
        ShowRoleAction $showRole,
    ): JsonResponse {
        $role = $this->performCreate($actor, $request, $createRole);
        $data = $showRole($actor, $role);

        return response()->json($data, 201);
    }

    private function performCreate(
        Authenticatable $actor,
        StoreRoleRequest $request,
        CreateRoleAction $createRole,
    ): Role {
        try {
            return $createRole($actor, $request->toInput());
        } catch (OwnerRoleDefinitionException) {
            throw ValidationException::withMessages([
                'slug' => ['The slug is reserved.'],
            ]);
        } catch (UnknownRoleDomainException $e) {
            throw ValidationException::withMessages([
                'domain' => [$e->getMessage()],
            ]);
        }
    }
}
