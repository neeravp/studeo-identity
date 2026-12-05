<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\RoleData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\OwnerRole;

final class ShowRoleAction
{
    public function __construct(
        private OwnerRole $ownerRole,
    ) {}

    public function __invoke(Authenticatable $actor, Role $role): RoleData
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        return $this->buildRoleData($role);
    }

    private function buildRoleData(Role $role): RoleData
    {
        return new RoleData(
            slug: $role->slug,
            name: $role->name,
            description: $role->description,
            owner: $this->ownerRole->is($role->slug),
            tier: $role->tier->value,
            domain: $role->domain,
            abilities: $role->abilityNames(),
            holders: $this->countHolders($role),
        );
    }

    private function countHolders(Role $role): int
    {
        return $role->users_count ?? $role->users()->count();
    }
}
