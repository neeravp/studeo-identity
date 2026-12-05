<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Studeo\Identity\Actions\ListEmailChangesAction;
use Studeo\Identity\Support\UserKey;

final class ListEmailChangesController
{
    public function __invoke(
        Authenticatable $actor,
        ListEmailChangesAction $action,
        string $user,
    ): JsonResponse {
        return response()->json($action($actor, UserKey::findOrFail($user)));
    }
}
