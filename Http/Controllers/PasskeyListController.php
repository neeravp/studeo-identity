<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ListPasskeysAction;

final class PasskeyListController
{
    public function __invoke(Request $request, ListPasskeysAction $list): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        return response()->json($list($user, $user));
    }
}
