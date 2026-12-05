<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Turns two-factor authentication off: the secret, the recovery codes and the confirmation are cleared.
 */
final class DisableTwoFactorAction
{
    public function __construct(
        private readonly DisableTwoFactorAuthentication $disable,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        ($this->disable)($user);
    }
}
