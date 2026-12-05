<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class OtherDevicesLoggedOut
{
    public function __construct(
        public int|string $userId,
    ) {}
}
