<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class PendingEmailData extends OutputData
{
    public function __construct(
        public string $address,
        public bool $confirmed,
        public ?string $appliesAt,
    ) {}
}
