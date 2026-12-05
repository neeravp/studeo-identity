<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class RoleDeleted
{
    public function __construct(
        public int $roleId,
        public string $slug,
    ) {}
}
