<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class EmailChangeNotPendingException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('There is no pending email change.');
    }
}
