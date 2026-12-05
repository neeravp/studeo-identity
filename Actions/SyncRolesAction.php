<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\OwnerRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Slug;

final class SyncRolesAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private RoleHierarchy $tiers,
    ) {}

    /**
     * @param  list<string>  $slugs
     */
    public function __invoke(Authenticatable $actor, Model $user, array $slugs): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $uniqueSlugs = $this->uniqueSlugs($slugs);
        $rolesBySlug = $this->resolveRolesBySlug($uniqueSlugs);

        $this->ensureNoUnauthorizedProtectedRoles($uniqueSlugs, $rolesBySlug, $user);
        $this->tiers->ensureMayChangeRoles($actor, $user, $uniqueSlugs);

        [$detachedRoles, $attachedRoles] = DB::transaction(
            fn (): array => $this->synchronizeOrdinaryRoles($user, $uniqueSlugs, $rolesBySlug)
        );

        $this->dispatchSyncEvents($actor, $user, $detachedRoles, $attachedRoles);
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function uniqueSlugs(array $slugs): array
    {
        return array_values(array_unique(array_map(Slug::normalize(...), $slugs)));
    }

    /**
     * @param  list<string>  $slugs
     * @return array<string, Role>
     */
    private function resolveRolesBySlug(array $slugs): array
    {
        /** @var Collection<int, Role> $roles */
        $roles = Role::query()->whereIn('slug', $slugs)->get();
        $rolesBySlug = [];

        foreach ($roles as $role) {
            $rolesBySlug[$role->slug] = $role;
        }

        foreach ($slugs as $slug) {
            $this->ensureRoleExists($slug, $rolesBySlug);
        }

        return $rolesBySlug;
    }

    /**
     * @param  array<string, Role>  $rolesBySlug
     */
    private function ensureRoleExists(string $slug, array $rolesBySlug): void
    {
        if (! isset($rolesBySlug[$slug])) {
            throw new RoleNotFoundException($slug);
        }
    }

    /**
     * @param  list<string>  $slugs
     * @param  array<string, Role>  $rolesBySlug
     */
    private function ensureNoUnauthorizedProtectedRoles(array $slugs, array $rolesBySlug, Model $user): void
    {
        foreach ($slugs as $slug) {
            $this->ensureAuthorizedProtectedRole($slug, $rolesBySlug[$slug], $user);
        }
    }

    private function ensureAuthorizedProtectedRole(string $slug, Role $role, Model $user): void
    {
        if ($this->isUnauthorizedProtectedRole($slug, $role, $user)) {
            throw new OwnerRoleException($slug);
        }
    }

    private function isUnauthorizedProtectedRole(string $slug, Role $role, Model $user): bool
    {
        return $this->ownerRole->is($slug) && ! $this->userHoldsRole($role, $user);
    }

    private function userHoldsRole(Role $role, Model $user): bool
    {
        return $role->users()->whereKey($user->getKey())->exists();
    }

    /**
     * @param  list<string>  $slugs
     * @param  array<string, Role>  $rolesBySlug
     * @return array{0: list<Role>, 1: list<Role>}
     */
    private function synchronizeOrdinaryRoles(Model $user, array $slugs, array $rolesBySlug): array
    {
        $currentOrdinaryRoles = $this->currentOrdinaryRoles($user);
        $targetOrdinaryRoles = $this->targetOrdinaryRoles($slugs, $rolesBySlug);

        $detachedRoles = $this->detachStaleOrdinaryRoles($user, $currentOrdinaryRoles, $targetOrdinaryRoles);
        $attachedRoles = $this->attachMissingOrdinaryRoles($user, $currentOrdinaryRoles, $targetOrdinaryRoles);

        return [$detachedRoles, $attachedRoles];
    }

    /**
     * @return list<Role>
     */
    private function currentOrdinaryRoles(Model $user): array
    {
        /** @var Collection<int, Role> $currentRoles */
        $currentRoles = Role::query()
            ->whereHas('users', fn (Builder $query) => $query->whereKey($user->getKey()))
            ->get();

        return array_values($currentRoles->filter(
            fn (Role $role): bool => ! $this->ownerRole->is($role->slug)
        )->all());
    }

    /**
     * @param  list<string>  $slugs
     * @param  array<string, Role>  $rolesBySlug
     * @return array<string, Role>
     */
    private function targetOrdinaryRoles(array $slugs, array $rolesBySlug): array
    {
        $ordinarySlugs = array_values(array_filter(
            $slugs,
            fn (string $slug): bool => ! $this->ownerRole->is($slug)
        ));

        $target = [];

        foreach ($ordinarySlugs as $slug) {
            $target[$slug] = $rolesBySlug[$slug];
        }

        return $target;
    }

    /**
     * @param  list<Role>  $currentOrdinaryRoles
     * @param  array<string, Role>  $targetOrdinaryRoles
     * @return list<Role>
     */
    private function detachStaleOrdinaryRoles(Model $user, array $currentOrdinaryRoles, array $targetOrdinaryRoles): array
    {
        $staleRoles = array_values(array_filter(
            $currentOrdinaryRoles,
            fn (Role $role): bool => ! isset($targetOrdinaryRoles[$role->slug])
        ));

        foreach ($staleRoles as $role) {
            $role->users()->detach($user->getKey());
        }

        return $staleRoles;
    }

    /**
     * @param  list<Role>  $currentOrdinaryRoles
     * @param  array<string, Role>  $targetOrdinaryRoles
     * @return list<Role>
     */
    private function attachMissingOrdinaryRoles(Model $user, array $currentOrdinaryRoles, array $targetOrdinaryRoles): array
    {
        $currentSlugs = array_fill_keys(
            array_map(fn (Role $role): string => $role->slug, $currentOrdinaryRoles),
            true
        );

        $missingRoles = array_values(array_filter(
            $targetOrdinaryRoles,
            fn (Role $role): bool => ! isset($currentSlugs[$role->slug])
        ));

        foreach ($missingRoles as $role) {
            $role->users()->attach($user->getKey());
        }

        return $missingRoles;
    }

    /**
     * @param  list<Role>  $detachedRoles
     * @param  list<Role>  $attachedRoles
     */
    private function dispatchSyncEvents(Authenticatable $actor, Model $user, array $detachedRoles, array $attachedRoles): void
    {
        foreach ($detachedRoles as $role) {
            event(new UserRoleRevoked($user, $role->slug, $actor->getAuthIdentifier()));
        }

        foreach ($attachedRoles as $role) {
            event(new UserRoleAssigned($user, $role->slug, $actor->getAuthIdentifier()));
        }
    }
}
