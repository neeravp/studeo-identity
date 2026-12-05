<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\AssignableRoleData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\OwnerRole;

final class ListAssignableRolesAction
{
    public function __construct(
        private OwnerRole $ownerRole,
    ) {}

    /**
     * @return list<AssignableRoleData>
     */
    public function __invoke(Authenticatable $actor): array
    {
        Gate::forUser($actor)->authorize('identity.list-assignable-roles');

        $roles = $this->loadCandidateRoles($actor);
        $allowed = $this->withoutReservedRoles($roles);
        $sorted = $this->sortBySlug($allowed);

        return $this->toAssignableRoleDataList($sorted);
    }

    /**
     * @return Collection<int, Role>
     */
    private function loadCandidateRoles(Authenticatable $actor): Collection
    {
        assert($actor instanceof Model);

        return Role::query()->assignableBy($actor)->get();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, Role>
     */
    private function withoutReservedRoles(Collection $roles): Collection
    {
        return $roles->reject(
            fn (Role $role): bool => $this->ownerRole->is($role->slug)
        )->values();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, Role>
     */
    private function sortBySlug(Collection $roles): Collection
    {
        return $roles->sortBy('slug')->values();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<AssignableRoleData>
     */
    private function toAssignableRoleDataList(Collection $roles): array
    {
        return $roles->map(
            fn (Role $role): AssignableRoleData => new AssignableRoleData(
                slug: $role->slug,
                name: $role->name,
                description: $role->description,
            )
        )->all();
    }
}
