<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class RoleNotFoundException extends RuntimeException
{
    public function __construct(string $slug)
    {
        parent::__construct(
            "The role [{$slug}] does not exist. Create the role with a database seeder or migration first."
        );
    }
}
