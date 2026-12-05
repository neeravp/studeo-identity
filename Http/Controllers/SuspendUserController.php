<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\SuspendUserAction;
use Studeo\Identity\Http\Requests\UserManagementRequest;
use Studeo\Identity\Support\UserKey;

final class SuspendUserController
{
    public function __invoke(
        UserManagementRequest $request,
        Authenticatable $actor,
        SuspendUserAction $action,
        string $user,
    ): Response {
        $action($actor, UserKey::findOrFail($user), $request->reason());

        return response()->noContent();
    }
}
