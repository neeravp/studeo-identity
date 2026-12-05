<?php

declare(strict_types=1);

namespace Studeo\Identity\Contracts;

use Studeo\Identity\Data\AuthorData;

interface UserLookupContract
{
    /**
     * Find author metadata by user identifier for byline presentation.
     */
    public function findAuthor(int|string $id): ?AuthorData;

    /**
     * Find author metadata by username for public profile routing.
     */
    public function findAuthorByUsername(string $username): ?AuthorData;

    /**
     * Determine if the user holds the given role slug.
     */
    public function hasRole(int|string $id, string $roleSlug): bool;
}
