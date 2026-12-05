<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ListRolesAction;

final class RoleIndexController
{
    public function __invoke(Request $request, ListRolesAction $listRoles): JsonResponse
    {
        $actor = $request->user();
        if ($actor === null) {
            throw new AuthenticationException;
        }

        $roles = $listRoles($actor);

        return response()->json($roles);
    }
}
