<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class UnsupportedSessionDriverException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'The list of active sessions needs the database session driver.'
        );
    }
}
