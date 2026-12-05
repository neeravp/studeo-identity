<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Studeo\Identity\Actions\UpdateUsernameAction;
use Studeo\Identity\Http\Requests\UpdateUsernameRequest;
use Studeo\Identity\Models\UserProfile;

final class UpdateUsernameController
{
    public function __invoke(
        UpdateUsernameRequest $request,
        UpdateUsernameAction $action,
    ): JsonResponse {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $action($actor, $actor, (string) $request->validated('username'));

        $stored = UserProfile::query()->forUser($actor)->value('username');

        return response()->json(['username' => $stored], 200);
    }
}
