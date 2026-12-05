<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class FortifyGuardMismatchException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'The configuration key fortify.guard must name the default guard of auth.defaults.guard while the session driver is database. '
            .'The database session handler records the user of the default guard only, so the list of sessions would be empty and the other sessions would not end.'
        );
    }
}
