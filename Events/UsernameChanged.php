<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

use Illuminate\Database\Eloquent\Model;

final readonly class UsernameChanged
{
    public function __construct(
        public Model $user,
        public string $oldUsername,
        public string $newUsername,
    ) {}
}
