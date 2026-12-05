<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class AbilityNotMappableException extends RuntimeException
{
    public static function reserved(string $ability): self
    {
        return new self("The ability [{$ability}] is reserved by Identity and cannot be mapped to a role.");
    }

    public static function outsideDomain(string $ability, string $domain): self
    {
        return new self("The ability [{$ability}] is not an ability of the domain [{$domain}] and cannot be mapped to a role of that domain.");
    }

    public static function unknown(string $ability): self
    {
        return new self("The ability [{$ability}] is not in the ability catalogue and cannot be mapped to a role.");
    }
}
