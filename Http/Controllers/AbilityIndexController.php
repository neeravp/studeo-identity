<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Studeo\Identity\Actions\ListAbilitiesAction;

final class AbilityIndexController
{
    public function __invoke(Request $request, ListAbilitiesAction $listAbilities): JsonResponse
    {
        $actor = $request->user();
        if ($actor === null) {
            throw new AuthenticationException;
        }

        $abilities = $listAbilities($actor);

        return response()->json($abilities);
    }
}
