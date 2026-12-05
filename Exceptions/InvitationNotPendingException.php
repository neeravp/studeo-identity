<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class InvitationNotPendingException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'The invitation is not pending. It was never sent or has already been accepted.'
        );
    }
}
