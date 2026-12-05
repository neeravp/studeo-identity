<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Studeo\Identity\Actions\ShowUserAction;
use Studeo\Identity\Support\UserKey;

final class ShowUserController
{
    public function __invoke(
        Authenticatable $actor,
        ShowUserAction $action,
        string $user,
    ): JsonResponse {
        return response()->json(['data' => $action($actor, UserKey::findOrFail($user))]);
    }
}
