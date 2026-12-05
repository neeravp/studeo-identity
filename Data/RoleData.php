<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class RoleData extends OutputData
{
    /**
     * @param  list<string>  $abilities
     */
    public function __construct(
        public string $slug,
        public string $name,
        public ?string $description,
        public bool $owner,
        public string $tier,
        public ?string $domain,
        public array $abilities,
        public int $holders,
    ) {}
}
