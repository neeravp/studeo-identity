<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

/**
 * What the signed-in administrator may do to one listed user, so that a frontend need not repeat the
 * rules of `UserManagementPolicy`.
 */
final readonly class AdminUserAbilitiesData extends OutputData
{
    public function __construct(
        public bool $suspend,
        public bool $reinstate,
        public bool $delete,
        public bool $changeEmail,
    ) {}
}
