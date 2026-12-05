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

final class SyncRoleAbilitiesAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private AbilityRegistry $registry,
        private AbilityCatalogue $catalogue,
        private RoleHierarchy $tiers,
        private RoleDomains $domains,
    ) {}

    /**
     * @param  list<string>  $abilities
     */
    public function __invoke(Authenticatable $actor, Role $role, array $abilities): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->ensureRoleIsNotReserved($role);
        $this->tiers->ensureMayDefine($actor, $role);

        $normalized = $this->resolveAndValidateAbilities($abilities);
        $this->domains->ensureAbilitiesFit($role->domain, $normalized);

        $changes = DB::transaction(fn (): array => $this->performSync($role, $normalized));

        $this->dispatchSyncEventIfChanged($role, $changes);
    }

    private function ensureRoleIsNotReserved(Role $role): void
    {
        if ($this->ownerRole->is($role->slug)) {
            throw new OwnerRoleDefinitionException($role->slug);
        }
    }

    /**
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private function resolveAndValidateAbilities(array $abilities): array
    {
        $unique = array_values(array_unique($abilities));

        foreach ($unique as $ability) {
            RoleAbility::ensureMappable($ability, $this->registry, $this->catalogue);
        }

        return $unique;
    }

    /**
     * @param  list<string>  $targetAbilities
     * @return array{attached: list<string>, detached: list<string>}
     */
    private function performSync(Role $role, array $targetAbilities): array
    {
        return $this->lockRole($role)->syncAbilities($targetAbilities);
    }

    private function lockRole(Role $role): Role
    {
        return Role::query()->whereKey($role->getKey())->lockForUpdate()->first()
            ?? throw new RoleNotFoundException($role->slug);
    }

    /**
     * @param  array{attached: list<string>, detached: list<string>}  $changes
     */
    private function dispatchSyncEventIfChanged(Role $role, array $changes): void
    {
        if (! $this->hasChanges($changes)) {
            return;
        }

        event(new RoleAbilitiesMapped(
            $role->id,
            $role->slug,
            $changes['attached'],
            $changes['detached']
        ));
    }

    /**
     * @param  array{attached: list<string>, detached: list<string>}  $changes
     */
    private function hasChanges(array $changes): bool
    {
        return $changes['attached'] !== [] || $changes['detached'] !== [];
    }
}
