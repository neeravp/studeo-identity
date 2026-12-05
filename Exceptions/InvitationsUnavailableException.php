<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class InvitationsUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'User invitations are unavailable because Fortify password reset feature is disabled. Enable Features::resetPasswords() in config/fortify.php.'
        );
    }
}
