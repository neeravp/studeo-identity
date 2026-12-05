<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

use Illuminate\Database\Eloquent\Model;

final readonly class UserRoleAssigned
{
    public function __construct(
        public Model $user,
        public string $roleSlug,
        public int|string|null $actorId = null,
    ) {}
}
