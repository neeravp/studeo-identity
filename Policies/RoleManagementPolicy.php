<?php

declare(strict_types=1);

namespace Studeo\Identity\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\Tier;

final class RoleManagementPolicy
{
    public function __construct(
        private RoleHierarchy $tiers,
    ) {}

    /**
     * Defining roles and the other duties of the administrator group: the Owner and the Global Admin.
     */
    public function manageRoles(Authenticatable $actor): bool
    {
        return $this->tiers->rank($actor) >= Tier::GlobalAdmin->rank();
    }

    public function holdsRole(Authenticatable $actor, string $slug): bool
    {
        $roleSlug = Slug::normalize($slug);

        if (! $this->canAuthorizeRole($actor, $roleSlug)) {
            return false;
        }

        /** @var Model $actor */
        return $this->actorHoldsRole($actor, $roleSlug);
    }

    private function canAuthorizeRole(Authenticatable $actor, string $slug): bool
    {
        return $this->isEloquentModel($actor) && $this->isValidSlug($slug);
    }

    private function isEloquentModel(Authenticatable $actor): bool
    {
        return $actor instanceof Model;
    }

    /**
     * @phpstan-assert-if-true string $slug
     */
    private function isValidSlug(mixed $slug): bool
    {
        return is_string($slug) && $slug !== '';
    }

    private function actorHoldsRole(Model $actor, string $slug): bool
    {
        return in_array($slug, Role::slugsHeldBy($actor), true);
    }
}
