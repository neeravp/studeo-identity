<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class RoleInUseException extends RuntimeException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function hasHolders(string $slug): self
    {
        return new self("The role [{$slug}] is held by users. Remove it from them before deleting it.");
    }

    public static function isDefaultRole(string $slug): self
    {
        return new self("The role [{$slug}] is the default role and cannot be deleted.");
    }
}
