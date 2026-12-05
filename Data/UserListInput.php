<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;
use Studeo\Identity\Support\UserListLimits;
use Studeo\Identity\Support\UserListSorts;

/**
 * What an administrator asks of the user list: a page, an order, filters and a search text. The
 * form request checks the shape; `ListUsersAction` checks the values.
 */
final readonly class UserListInput extends InputData
{
    protected function __construct(
        public int $page,
        public int $perPage,
        public string $sort,
        public ?string $status,
        public ?string $invitation,
        public ?string $role,
        public ?string $search,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  the keys `page`, `per_page`, `sort`, `status`, `invitation`, `role` and `q`; a missing key takes the default
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            page: (int) ($payload['page'] ?? 1),
            perPage: (int) ($payload['per_page'] ?? UserListLimits::DEFAULT_PER_PAGE),
            sort: (string) ($payload['sort'] ?? UserListSorts::DEFAULT),
            status: self::text($payload['status'] ?? null),
            invitation: self::text($payload['invitation'] ?? null),
            role: self::text($payload['role'] ?? null),
            search: self::text($payload['q'] ?? null),
        );
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
