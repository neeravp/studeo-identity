<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Laravel\Fortify\Actions\ConfirmPassword;

final class ConfirmPasswordByUserKey extends ConfirmPassword
{
    public function __invoke(StatefulGuard $guard, $user, ?string $password = null): bool
    {
        assert($user instanceof Authenticatable);

        return $guard->validate([
            $user->getAuthIdentifierName() => $user->getAuthIdentifier(),
            'password' => $password,
        ]);
    }
}
