<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * Who must have a second factor, as the key `identity.require_second_factor` says it.
 */
enum SecondFactorScope
{
    case Nobody;
    case Admins;
    case Everybody;
}
