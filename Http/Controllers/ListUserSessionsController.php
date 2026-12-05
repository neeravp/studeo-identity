<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ListUserSessionsAction;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;

final class ListUserSessionsController
{
    public function __invoke(
        Request $request,
        ListUserSessionsAction $action,
    ): JsonResponse {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $sessions = $action($actor, $actor, $currentSessionId);
        } catch (UnsupportedSessionDriverException $e) {
            abort(501, $e->getMessage());
        }

        return response()->json($sessions);
    }
}
