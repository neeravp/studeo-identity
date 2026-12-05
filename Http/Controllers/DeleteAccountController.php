<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\DeleteAccountAction;
use Studeo\Identity\Exceptions\AccountDeletionVetoedException;
use Studeo\Identity\Exceptions\LastOwnerException;

final class DeleteAccountController
{
    public function __invoke(
        Request $request,
        DeleteAccountAction $action,
    ): Response {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        try {
            $action($actor, $actor);
        } catch (LastOwnerException) {
            throw ValidationException::withMessages([
                'user' => ['You are the only holder of the owner role and cannot delete your account.'],
            ]);
        } catch (AccountDeletionVetoedException $e) {
            throw ValidationException::withMessages([
                'user' => [$e->reason],
            ]);
        }

        $this->endBrowserSession($request, $actor);

        return response()->noContent();
    }

    private function endBrowserSession(Request $request, Authenticatable $actor): void
    {
        // The account is gone and nothing must be saved; an empty remember token keeps logout() from saving the deleted model.
        $actor->setRememberToken('');
        Auth::guard((string) config('fortify.guard'))->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
