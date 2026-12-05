<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Models;

/** Host user test fixture that does not hash passwords itself. */
class HostUserWithoutPasswordCast extends HostUser
{
    protected function casts(): array
    {
        $casts = parent::casts();
        unset($casts['password']);

        return $casts;
    }
}
