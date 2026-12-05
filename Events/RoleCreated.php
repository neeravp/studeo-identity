<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class RoleCreated
{
    public function __construct(
        public int $roleId,
        public string $slug,
        public string $name,
    ) {}
}
