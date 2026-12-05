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
use Studeo\Identity\Models\RoleDomains;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\OwnerRole;

final class MapRoleAbilityAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private AbilityRegistry $registry,
        private AbilityCatalogue $catalogue,
        private RoleHierarchy $tiers,
        private RoleDomains $domains,
    ) {}

    public function __invoke(Authenticatable $actor, Role $role, string $ability): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->ensureRoleIsNotReserved($role);
        $this->tiers->ensureMayDefine($actor, $role);
        RoleAbility::ensureMappable($ability, $this->registry, $this->catalogue);
        $this->domains->ensureAbilitiesFit($role->domain, [$ability]);

        $mapped = DB::transaction(fn (): bool => $this->performMapping($role, $ability));

        if ($mapped) {
            $this->dispatchMappedEvent($role, [$ability], []);
        }
    }

    private function ensureRoleIsNotReserved(Role $role): void
    {
        if ($this->ownerRole->is($role->slug)) {
            throw new OwnerRoleDefinitionException($role->slug);
        }
    }

    private function performMapping(Role $role, string $ability): bool
    {
        $locked = $this->lockRole($role);

        if ($this->isAlreadyMapped($locked, $ability)) {
            return false;
        }

        $this->createRoleAbility($locked, $ability);

        return true;
    }

    private function lockRole(Role $role): Role
    {
        return Role::query()->whereKey($role->getKey())->lockForUpdate()->first()
            ?? throw new RoleNotFoundException($role->slug);
    }

    private function isAlreadyMapped(Role $role, string $ability): bool
    {
        return RoleAbility::query()
            ->where('role_id', $role->id)
            ->where('ability', $ability)
            ->exists();
    }

    private function createRoleAbility(Role $role, string $ability): void
    {
        RoleAbility::query()->create([
            'role_id' => $role->id,
            'ability' => $ability,
        ]);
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
