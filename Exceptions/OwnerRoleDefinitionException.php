<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class OwnerRoleDefinitionException extends RuntimeException
{
    public function __construct(string $slug)
    {
        parent::__construct(
            "The role [{$slug}] is the owner role and cannot be created, changed or deleted by the role definition actions."
        );
    }
}
