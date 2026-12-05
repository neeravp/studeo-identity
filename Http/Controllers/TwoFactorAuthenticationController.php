<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\TwoFactorDisabledResponse;
use Laravel\Fortify\Contracts\TwoFactorEnabledResponse;
use Studeo\Identity\Actions\DisableTwoFactorAction;
use Studeo\Identity\Actions\EnableTwoFactorAction;

/**
 * Turns the two-factor authentication of the signed-in user on or off. The answers are those of Fortify (a redirect back with a status, or an empty body).
 */
final class TwoFactorAuthenticationController
{
    public function store(Request $request, EnableTwoFactorAction $enable): TwoFactorEnabledResponse
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $enable($actor, $actor, $request->boolean('force', false));

        return app(TwoFactorEnabledResponse::class);
    }

    public function destroy(Request $request, DisableTwoFactorAction $disable): TwoFactorDisabledResponse
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $disable($actor, $actor);

        return app(TwoFactorDisabledResponse::class);
    }
}
