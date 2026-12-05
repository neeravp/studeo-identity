<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * Where a user stands with the invitation by an administrator. A user who registered alone has none.
 * The value is the `invitation_status` of the administrator's user list and the value of its
 * `invitation` filter.
 */
enum InvitationStatus: string
{
    case None = 'none';
    case Pending = 'pending';
    case Accepted = 'accepted';
}
