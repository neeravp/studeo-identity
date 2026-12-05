<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;

final class AccountSuspendedException extends ValidationException
{
    public static function onLogin(): self
    {
        return self::withMessages([
            Fortify::username() => [__('Your account is suspended.')],
        ]);
    }

    public static function onPasskey(): self
    {
        return self::withMessages([
            'credential' => [__('Your account is suspended.')],
        ]);
    }
}
