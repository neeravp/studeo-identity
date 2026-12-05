<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class UnknownRoleDomainException extends RuntimeException
{
    public function __construct(string $domain)
    {
        parent::__construct(
            "The domain [{$domain}] is not the domain of any ability in the ability catalogue."
        );
    }
}
