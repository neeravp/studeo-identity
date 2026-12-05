<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\DeleteUserAction;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Http\Requests\UserManagementRequest;
use Studeo\Identity\Support\UserKey;

final class DeleteUserController
{
    public function __invoke(
        UserManagementRequest $request,
        Authenticatable $actor,
        DeleteUserAction $action,
        string $user,
    ): Response {
        $this->performDelete($action, $actor, UserKey::findOrFail($user), $request->reason());

        return response()->noContent();
    }

    private function performDelete(
        DeleteUserAction $action,
        Authenticatable $actor,
        Model $target,
        ?string $reason,
    ): void {
        try {
            $action($actor, $target, $reason);
        } catch (LastOwnerException) {
            throw ValidationException::withMessages([
                'user' => ['The user is the only holder of the owner role and cannot be deleted.'],
            ]);
        }
    }
}
