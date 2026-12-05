<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ShowProfileAction;

final class ShowProfileController
{
    public function __invoke(
        Request $request,
        ShowProfileAction $action,
    ): JsonResponse {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        return response()->json($action($actor, $actor));
    }
}
