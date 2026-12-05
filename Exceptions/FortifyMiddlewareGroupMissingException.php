<?php

declare(strict_types=1);

namespace Studeo\Identity\Exceptions;

use RuntimeException;

final class FortifyMiddlewareGroupMissingException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'The configuration key fortify.middleware must contain the group web. '
            .'Identity adds its suspension check and its session guard to that group; without it a suspended user keeps a live session.'
        );
    }
}
