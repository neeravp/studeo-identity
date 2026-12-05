<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

final class EnableTwoFactorKeepingConfirmedSecret extends EnableTwoFactorAuthentication
{
    public function __invoke($user, $force = false): void
    {
        parent::__invoke($user, $force === true && $user->two_factor_confirmed_at === null);
    }
}
