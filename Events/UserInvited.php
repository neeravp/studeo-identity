<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class UserInvited
{
    public function __construct(
        public int|string $userId,
        public int|string $inviterId,
        public bool $isResend,
    ) {}
}
