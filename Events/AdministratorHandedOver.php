<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class AdministratorHandedOver
{
    public function __construct(
        public int|string $fromUserId,
        public int|string $toUserId,
    ) {}
}
