<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Models\Role;

final class RoleShowController
{
    public function __invoke(Request $request, string $role, ShowRoleAction $showRole): JsonResponse
    {
        $actor = $request->user();
        if ($actor === null) {
            throw new AuthenticationException;
        }

        $roleModel = $this->resolveRoleBySlug($role);

        $data = $showRole($actor, $roleModel);

        return response()->json($data);
    }

    private function resolveRoleBySlug(string $slug): Role
    {
        $role = Role::query()->forSlug($slug)->first();
        if ($role === null) {
            abort(404);
        }

        return $role;
    }
}
