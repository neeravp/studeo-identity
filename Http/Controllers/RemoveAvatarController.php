<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\RemoveAvatarAction;

final class RemoveAvatarController
{
    public function __invoke(Request $request, RemoveAvatarAction $action): Response
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $action($actor, $actor);

        return response()->noContent();
    }
}
