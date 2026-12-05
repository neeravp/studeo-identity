<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\PublicAction;

#[PublicAction('Tells whether the first administrator exists before anyone is signed in.')]
final class AdministratorExistsAction
{
    public function __construct(
        private OwnerRole $ownerRole,
    ) {}

    public function __invoke(): bool
    {
        $role = Role::query()->forSlug($this->ownerRole->slug())->first();

        if ($role === null) {
            return false;
        }

        return $role->users()->exists();
    }
}
