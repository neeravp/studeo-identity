<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class EmailChangeData extends OutputData
{
    public function __construct(
        public string $oldEmail,
        public string $newEmail,
        public string $changedAt,
    ) {}
}
