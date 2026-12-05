<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\ConfirmEmailChangeAction;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;

final class ConfirmEmailChangeController
{
    public function __invoke(
        Request $request,
        ConfirmEmailChangeAction $action,
    ): Response|RedirectResponse {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $change = $request->route('change');
        assert(is_string($change));

        try {
            $action($actor, $actor, $change);
        } catch (EmailChangeNotPendingException) {
            abort(404);
        }

        return $request->wantsJson()
            ? response()->noContent()
            : redirect()->to((string) config('fortify.home'));
    }
}
