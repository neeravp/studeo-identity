<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\RoleDeleted;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Exceptions\RoleInUseException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\DefaultRole;
use Studeo\Identity\Support\OwnerRole;

final class DeleteRoleAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private DefaultRole $defaultRole,
        private RoleHierarchy $tiers,
    ) {}

    public function __invoke(Authenticatable $actor, Role $role): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');
        $this->tiers->ensureMayDefine($actor, $role);

        $deletedRole = DB::transaction(fn (): Role => $this->performDeletion($role));

        $this->dispatchDeletedEvent($deletedRole);
    }

    private function performDeletion(Role $role): Role
    {
        $locked = $this->lockRole($role);

        $this->ensureRoleIsNotReserved($locked);
        $this->ensureRoleIsNotDefaultRole($locked);
        $this->ensureRoleHasNoHolders($locked);

        $locked->delete();

        return $locked;
    }

    private function lockRole(Role $role): Role
    {
        return Role::query()->whereKey($role->getKey())->lockForUpdate()->first()
            ?? throw new RoleNotFoundException($role->slug);
    }

    private function ensureRoleIsNotReserved(Role $role): void
    {
        if ($this->ownerRole->is($role->slug)) {
            throw new OwnerRoleDefinitionException($role->slug);
        }
    }

    private function ensureRoleIsNotDefaultRole(Role $role): void
    {
        if ($this->defaultRole->slug() === $role->slug) {
            throw RoleInUseException::isDefaultRole($role->slug);
        }
    }

    private function ensureRoleHasNoHolders(Role $role): void
    {
        if ($role->users()->exists()) {
            throw RoleInUseException::hasHolders($role->slug);
        }
    }

    private function dispatchDeletedEvent(Role $role): void
    {
        event(new RoleDeleted($role->id, $role->slug));
    }
}
