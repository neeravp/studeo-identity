<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Slug;

final class RevokeRoleAction
{
    public function __construct(
        private OwnerRole $ownerRole,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, string $slug): void
    {
        $roleSlug = Slug::normalize($slug);

        Gate::forUser($actor)->authorize('identity.assign-role', [$user, $roleSlug]);

        $revoked = DB::transaction(fn (): bool => $this->performRevocation($user, $roleSlug));

        if ($revoked) {
            $this->dispatchRevokedEvent($actor, $user, $roleSlug);
        }
    }

    private function performRevocation(Model $user, string $slug): bool
    {
        $role = $this->lockRoleBySlug($slug);

        if (! $this->userHoldsRole($role, $user)) {
            return false;
        }

        if ($this->isLastProtectedHolder($slug, $role)) {
            throw new LastOwnerException($slug);
        }

        $this->detachRole($role, $user);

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

    private function isLastProtectedHolder(string $slug, Role $role): bool
    {
        return $this->ownerRole->is($slug) && $this->isSoleHolder($role);
    }

    private function isSoleHolder(Role $role): bool
    {
        return $role->users()->count() === 1;
    }

    private function detachRole(Role $role, Model $user): void
    {
        $role->users()->detach($user->getKey());
    }

    private function dispatchRevokedEvent(Authenticatable $actor, Model $user, string $slug): void
    {
        event(new UserRoleRevoked($user, $slug, $actor->getAuthIdentifier()));
    }
}
