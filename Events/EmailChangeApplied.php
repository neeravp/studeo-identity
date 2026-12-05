<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class EmailChangeApplied
{
    public function __construct(
        public int|string $userId,
        public string $oldEmail,
        public string $newEmail,
    ) {}
}
