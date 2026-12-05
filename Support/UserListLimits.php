<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * The numbers that bound the administrator's user list.
 */
final class UserListLimits
{
    public const int DEFAULT_PER_PAGE = 25;

    public const int MAXIMUM_PER_PAGE = 100;

    public const int MAXIMUM_PAGE = 1_000_000;

    public const int MINIMUM_SEARCH_LENGTH = 2;

    public const int MAXIMUM_SEARCH_LENGTH = 100;
}
