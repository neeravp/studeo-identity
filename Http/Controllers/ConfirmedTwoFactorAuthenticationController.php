<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\TwoFactorConfirmedResponse;
use Studeo\Identity\Actions\ConfirmTwoFactorAction;

/**
 * Confirms the two-factor secret of the signed-in user with a code. A missing code is a wrong code.
 */
final class ConfirmedTwoFactorAuthenticationController
{
    public function store(Request $request, ConfirmTwoFactorAction $confirm): TwoFactorConfirmedResponse
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $code = $request->input('code');

        $confirm($actor, $actor, is_string($code) ? $code : '');

        return app(TwoFactorConfirmedResponse::class);
    }
}
