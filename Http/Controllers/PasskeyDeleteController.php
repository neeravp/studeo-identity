<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Contracts\PasskeyDeletedResponse;
use Laravel\Passkeys\Passkey;
use Studeo\Identity\Actions\DeletePasskeyAction;

/**
 * The route `passkey.destroy`: the answer is the one of Laravel Passkeys (its response contract); the deleting is the Action of Identity. A passkey of
 * another user is refused with 403 before the Action runs, as the controller of Laravel Passkeys did.
 */
final class PasskeyDeleteController
{
    public function __invoke(Passkey $passkey, DeletePasskeyAction $delete): PasskeyDeletedResponse
    {
        $user = Auth::guard((string) config('passkeys.guard'))->user() ?? throw new AuthenticationException;

        abort_unless($passkey->user_id === $user->getAuthIdentifier(), 403);

        $delete($user, $user, (string) $passkey->getKey());

        return app(PasskeyDeletedResponse::class);
    }
}
