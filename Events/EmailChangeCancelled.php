<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class EmailChangeCancelled
{
    public function __construct(
        public int|string $userId,
        public string $newEmail,
    ) {}
}
