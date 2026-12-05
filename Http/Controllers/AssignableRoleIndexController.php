<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Studeo\Identity\Actions\ListAssignableRolesAction;

final class AssignableRoleIndexController
{
    public function __invoke(Authenticatable $actor, ListAssignableRolesAction $list): JsonResponse
    {
        return response()->json($list($actor), 200);
    }
}
