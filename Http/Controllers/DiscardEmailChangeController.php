<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\DiscardEmailChangeAction;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;

final class DiscardEmailChangeController
{
    public function __invoke(
        Request $request,
        DiscardEmailChangeAction $action,
    ): Response {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        try {
            $action($actor, $actor, $currentSessionId);
        } catch (EmailChangeNotPendingException) {
            abort(404);
        }

        return response()->noContent();
    }
}
