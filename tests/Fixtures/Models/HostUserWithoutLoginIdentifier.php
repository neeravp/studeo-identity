<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User;

class HostUserWithoutLoginIdentifier extends User
{
    protected $table = 'users';
}
