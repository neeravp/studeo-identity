<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * What the administrator's user list is asked for, after the values are checked: the order and the
 * filters. A filter that is null is not applied.
 */
final readonly class UserListCriteria
{
    public function __construct(
        public string $sortColumn,
        public bool $descending,
        public ?UserStatus $status,
        public ?InvitationStatus $invitation,
        public ?string $role,
        public ?string $search,
    ) {}
}
