<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class TwoFactorConfirmationRequiredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'Two-factor authentication is enabled but the confirm option is off. '
            .'Set the confirm option of Features::twoFactorAuthentication() to true '
            .'in config/fortify.php to fix this.'
        );
    }
}
