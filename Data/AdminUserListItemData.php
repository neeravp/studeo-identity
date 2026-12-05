<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

/**
 * One row of the administrator's user list.
 */
final readonly class AdminUserListItemData extends OutputData
{
    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $username,
        public string $email,
        public bool $emailVerified,
        public array $roles,
        public string $status,
        public string $invitationStatus,
        public ?string $createdAt,
        public AdminUserAbilitiesData $can,
    ) {}
}
