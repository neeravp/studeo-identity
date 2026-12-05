<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Studeo\Identity\Actions\UpdateProfileAction;
use Studeo\Identity\Http\Requests\UpdateProfileRequest;

final class UpdateProfileController
{
    public function __invoke(
        UpdateProfileRequest $request,
        UpdateProfileAction $action,
    ): Response {
        $actor = $request->user() ?? throw new AuthenticationException;
        assert($actor instanceof Model);

        $action($actor, $actor, $request->toInput());

        return response()->noContent();
    }
}
