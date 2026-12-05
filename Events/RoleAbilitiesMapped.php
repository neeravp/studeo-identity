<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class RoleAbilitiesMapped
{
    /**
     * @param  list<string>  $attached
     * @param  list<string>  $detached
     */
    public function __construct(
        public int $roleId,
        public string $slug,
        public array $attached,
        public array $detached,
    ) {}
}
