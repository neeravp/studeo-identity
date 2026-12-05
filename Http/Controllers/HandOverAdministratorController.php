<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\HandOverAdministratorAction;
use Studeo\Identity\Http\Requests\HandOverAdministratorRequest;
use Studeo\Identity\Support\UserKey;

final class HandOverAdministratorController
{
    public function __invoke(HandOverAdministratorRequest $request, Authenticatable $actor, HandOverAdministratorAction $handOver): Response
    {
        $target = $this->resolveTargetUser($request);

        $this->performHandover($handOver, $actor, $target);

        return $this->noContentResponse();
    }

    private function resolveTargetUser(HandOverAdministratorRequest $request): Model
    {
        return UserKey::find((string) $request->validated('user')) ?? throw $this->invalidUserException();
    }

    private function invalidUserException(): ValidationException
    {
        return ValidationException::withMessages([
            'user' => ['The selected user is invalid.'],
        ]);
    }

    private function performHandover(HandOverAdministratorAction $handOver, Authenticatable $actor, Model $target): void
    {
        $handOver($actor, $target);
    }

    private function noContentResponse(): Response
    {
        return response()->noContent();
    }
}
