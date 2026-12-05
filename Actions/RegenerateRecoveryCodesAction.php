<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

/**
 * Replaces the recovery codes of a user who has two-factor authentication on: the old codes stop working.
 */
final class RegenerateRecoveryCodesAction
{
    public function __construct(
        private readonly GenerateNewRecoveryCodes $generate,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        ($this->generate)($user);
    }
}
