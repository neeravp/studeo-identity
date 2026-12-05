<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\RoleData;
use Studeo\Identity\Models\Role;

final class ListRolesAction
{
    public function __construct(
        private ShowRoleAction $showRole,
    ) {}

    /**
     * @return list<RoleData>
     */
    public function __invoke(Authenticatable $actor): array
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $roles = $this->loadRoles();

        return $this->buildRoleDataList($actor, $roles);
    }

    /**
     * @return Collection<int, Role>
     */
    private function loadRoles(): Collection
    {
        return Role::query()
            ->with('abilities')
            ->withCount('users')
            ->orderBy('slug')
            ->get();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<RoleData>
     */
    private function buildRoleDataList(Authenticatable $actor, Collection $roles): array
    {
        return $roles->map(
            fn (Role $role): RoleData => ($this->showRole)($actor, $role)
        )->values()->all();
    }
}
