<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;

/**
 * Starts two-factor authentication: a secret and recovery codes, not yet confirmed. `$force` replaces an unconfirmed secret; a confirmed secret is never
 * replaced (the Fortify action that the container gives is the one of Identity, which ignores `$force` then).
 */
final class EnableTwoFactorAction
{
    public function __construct(
        private readonly EnableTwoFactorAuthentication $enable,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, bool $force = false): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        ($this->enable)($user, $force);

        if ($this->isStillToConfirm($user)) {
            // A new set-up starts the confirmation again (the key is the one of Fortify's own controller).
            request()->session()->remove('two_factor_confirming_at');
        }
    }

    private function isStillToConfirm(Model $user): bool
    {
        return Fortify::confirmsTwoFactorAuthentication() && $user->getAttribute('two_factor_secret') !== null && $user->getAttribute('two_factor_confirmed_at') === null && request()->hasSession();
    }
}
