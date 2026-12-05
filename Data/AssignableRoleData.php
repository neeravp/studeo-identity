<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class AssignableRoleData extends OutputData
{
    public function __construct(
        public string $slug,
        public string $name,
        public ?string $description,
    ) {}
}
