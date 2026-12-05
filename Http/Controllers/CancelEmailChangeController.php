<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\CancelEmailChangeAction;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;

final class CancelEmailChangeController
{
    public function __invoke(
        Request $request,
        CancelEmailChangeAction $action,
    ): Response|RedirectResponse {
        $change = $request->route('change');
        assert(is_string($change));

        try {
            $action($change);
        } catch (EmailChangeNotPendingException) {
            abort(404);
        }

        return $request->wantsJson()
            ? response()->noContent()
            : redirect()->to((string) config('fortify.home'));
    }
}
