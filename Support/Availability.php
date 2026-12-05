<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * The answer of an availability check: whether a value can be used, and if it cannot, why. The value is the word that a frontend shows.
 */
enum Availability: string
{
    case Available = 'available';
    case Unchanged = 'unchanged';
    case InvalidFormat = 'invalid_format';
    case Reserved = 'reserved';
    case Taken = 'taken';
    case Cooldown = 'cooldown';
}
