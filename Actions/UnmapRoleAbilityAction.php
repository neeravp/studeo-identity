<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\RoleAbilitiesMapped;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\OwnerRole;

final class UnmapRoleAbilityAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private AbilityRegistry $registry,
        private RoleHierarchy $tiers,
    ) {}

    public function __invoke(Authenticatable $actor, Role $role, string $ability): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->ensureRoleIsNotReserved($role);
        $this->tiers->ensureMayDefine($actor, $role);

        $deleted = DB::transaction(fn (): bool => $this->performUnmapping($role, $ability));

        if ($deleted) {
            $this->dispatchMappedEvent($role, [], [$ability]);
        }
    }

    private function ensureRoleIsNotReserved(Role $role): void
    {
        if ($this->ownerRole->is($role->slug)) {
            throw new OwnerRoleDefinitionException($role->slug);
        }
    }

    private function performUnmapping(Role $role, string $ability): bool
    {
        $locked = $this->lockRole($role);

        $deletedCount = RoleAbility::query()
            ->where('role_id', $locked->id)
            ->where('ability', $ability)
            ->delete();

        return $deletedCount > 0;
    }

    private function lockRole(Role $role): Role
    {
        return Role::query()->whereKey($role->getKey())->lockForUpdate()->first()
            ?? throw new RoleNotFoundException($role->slug);
    }

    /**
     * @param  list<string>  $attached
     * @param  list<string>  $detached
     */
    private function dispatchMappedEvent(Role $role, array $attached, array $detached): void
    {
        event(new RoleAbilitiesMapped($role->id, $role->slug, $attached, $detached));
    }
}
