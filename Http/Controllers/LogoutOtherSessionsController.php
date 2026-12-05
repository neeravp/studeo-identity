<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\LogoutOtherSessionsAction;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;

final class LogoutOtherSessionsController
{
    public function __invoke(
        Request $request,
        LogoutOtherSessionsAction $action,
    ): Response {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $action($actor, $actor, $currentSessionId);
        } catch (UnsupportedSessionDriverException $e) {
            abort(501, $e->getMessage());
        }

        return response()->noContent();
    }
}
