<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\RecoveryCodesGeneratedResponse;
use Studeo\Identity\Actions\RegenerateRecoveryCodesAction;
use Studeo\Identity\Actions\ShowTwoFactorAction;

/**
 * The recovery codes of the signed-in user: the list (empty when there is no secret) and a new list.
 */
final class RecoveryCodeController
{
    public function index(Request $request, ShowTwoFactorAction $show): JsonResponse
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        return response()->json($show($actor, $actor)->recoveryCodes);
    }

    public function store(Request $request, RegenerateRecoveryCodesAction $regenerate): RecoveryCodesGeneratedResponse
    {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $regenerate($actor, $actor);

        return app(RecoveryCodesGeneratedResponse::class);
    }
}
