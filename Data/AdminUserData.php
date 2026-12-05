<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class AdminUserData extends OutputData
{
    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $username,
        public string $email,
        public array $roles,
        public string $invitationStatus,
    ) {}
}
