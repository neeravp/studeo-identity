<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class LastOwnerException extends RuntimeException
{
    public function __construct(string $slug)
    {
        parent::__construct(
            "The user is the last remaining holder of the owner role [{$slug}] and it cannot be revoked."
        );
    }
}
