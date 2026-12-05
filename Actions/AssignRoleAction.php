<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Slug;

final class AssignRoleAction
{
    public function __invoke(Authenticatable $actor, Model $user, string $slug): void
    {
        $roleSlug = Slug::normalize($slug);

        Gate::forUser($actor)->authorize('identity.assign-role', [$user, $roleSlug]);

        $assigned = DB::transaction(fn (): bool => $this->performAssignment($user, $roleSlug));

        if ($assigned) {
            $this->dispatchAssignedEvent($actor, $user, $roleSlug);
        }
    }

    private function performAssignment(Model $user, string $slug): bool
    {
        $role = $this->lockRoleBySlug($slug);

        if ($this->userHoldsRole($role, $user)) {
            return false;
        }

        $this->attachRole($role, $user);

        return true;
    }

    private function lockRoleBySlug(string $slug): Role
    {
        return Role::query()->forSlug($slug)->lockForUpdate()->first()
            ?? throw new RoleNotFoundException($slug);
    }

    private function userHoldsRole(Role $role, Model $user): bool
    {
        return $role->users()->whereKey($user->getKey())->exists();
    }

    private function attachRole(Role $role, Model $user): void
    {
        $role->users()->attach($user->getKey());
    }

    private function dispatchAssignedEvent(Authenticatable $actor, Model $user, string $slug): void
    {
        event(new UserRoleAssigned($user, $slug, $actor->getAuthIdentifier()));
    }
}
