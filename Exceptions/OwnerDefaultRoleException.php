<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class OwnerDefaultRoleException extends RuntimeException
{
    public function __construct(string $slug)
    {
        parent::__construct(
            "The default role [{$slug}] is configured as the owner role. Registration cannot grant the owner role over HTTP. Configure an ordinary role or none."
        );
    }
}
