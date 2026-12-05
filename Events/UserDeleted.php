<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class UserDeleted
{
    public function __construct(
        public int|string $userId,
        public int|string $actorId,
        public ?string $userEmail,
        public ?string $reason,
    ) {}
}
