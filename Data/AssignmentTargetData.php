<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class AssignmentTargetData extends OutputData
{
    /**
     * @param  list<string>  $held
     * @param  list<AssignableRoleData>  $assignable
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $held,
        public array $assignable,
    ) {}
}
