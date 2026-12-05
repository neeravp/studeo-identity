<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * Whether a user may sign in. The value is the `status` of the administrator's user list and the
 * value of its `status` filter.
 */
enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
