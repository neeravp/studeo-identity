<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\UpdateAvatarAction;
use Studeo\Identity\Http\Requests\UpdateAvatarRequest;

final class UpdateAvatarController
{
    public function __invoke(
        UpdateAvatarRequest $request,
        UpdateAvatarAction $action,
    ): Response {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $action($actor, $actor, $request->picture());

        return response()->noContent();
    }
}
