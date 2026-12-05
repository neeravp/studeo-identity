<?php

declare(strict_types=1);

namespace Studeo\Identity\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Models\RoleHierarchy;

/**
 * Suspend, reinstate, delete and change the email of a user: the account-wide powers of the Owner
 * and the Global Admin, over a user strictly below them and never over themselves.
 */
final class UserManagementPolicy
{
    public function __construct(
        private readonly RoleManagementPolicy $roleManagementPolicy,
        private readonly RoleHierarchy $tiers,
    ) {}

    public function suspendUser(Authenticatable $actor, Model $target): bool
    {
        return $this->canManageUser($actor, $target);
    }

    public function deleteUser(Authenticatable $actor, Model $target): bool
    {
        return $this->canManageUser($actor, $target);
    }

    public function changeUserEmail(Authenticatable $actor, Model $target): bool
    {
        return $this->canManageUser($actor, $target);
    }

    private function canManageUser(Authenticatable $actor, Model $target): bool
    {
        return $this->roleManagementPolicy->manageRoles($actor)
            && $this->isNotActor($actor, $target)
            && $this->tiers->manages($actor, $target);
    }

    private function isNotActor(Authenticatable $actor, Model $target): bool
    {
        return $actor instanceof Model && ! $actor->is($target);
    }
}
