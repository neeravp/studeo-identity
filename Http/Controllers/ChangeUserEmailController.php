<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\ChangeUserEmailAction;
use Studeo\Identity\Http\Requests\ChangeUserEmailRequest;
use Studeo\Identity\Support\UserKey;

final class ChangeUserEmailController
{
    public function __invoke(
        ChangeUserEmailRequest $request,
        Authenticatable $actor,
        ChangeUserEmailAction $action,
        string $user,
    ): Response {
        $action($actor, UserKey::findOrFail($user), $request->email());

        return response()->noContent();
    }
}
