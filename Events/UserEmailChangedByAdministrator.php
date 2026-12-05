<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class UserEmailChangedByAdministrator
{
    public function __construct(
        public int|string $userId,
        public int|string $actorId,
        public string $oldEmail,
        public string $newEmail,
    ) {}
}
