<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class AdministratorExistsException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'An administrator already exists. Identity creates at most one initial administrator; grant the administrator role to additional users with AssignRoleAction.'
        );
    }
}
