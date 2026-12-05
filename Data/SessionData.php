<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class SessionData extends OutputData
{
    public function __construct(
        public string $id,
        public ?string $ipAddress,
        public ?string $userAgent,
        public string $label,
        public int $lastActivity,
        public bool $isCurrentDevice,
    ) {}
}
