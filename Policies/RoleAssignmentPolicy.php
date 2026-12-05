<?php

declare(strict_types=1);

namespace Studeo\Identity\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\Slug;

final class RoleAssignmentPolicy
{
    public function __construct(
        private RoleHierarchy $tiers,
    ) {}

    public function listAssignableRoles(Authenticatable $actor): bool
    {
        return $this->isEloquentModel($actor);
    }

    public function showAssignmentTarget(Authenticatable $actor, Model $target): bool
    {
        return $this->isEloquentModel($actor) && $this->tiers->mayReach($actor, $target);
    }

    /**
     * The Owner may give any role, the owner role included: the route refuses the owner role in its
     * middleware, and the hand-over is the way to move it. Every other actor gives only the roles of
     * `Role::assignableBy`, to a user strictly below.
     */
    public function assignRole(Authenticatable $actor, Model $target, string $slug): bool
    {
        return $actor instanceof Model
            && $this->tiers->mayReach($actor, $target)
            && $this->mayGive($actor, $slug);
    }

    private function mayGive(Model $actor, string $slug): bool
    {
        return $this->tiers->isOwner($actor)
            || Role::query()->assignableBy($actor)->forSlug(Slug::normalize($slug))->exists();
    }

    private function isEloquentModel(Authenticatable $actor): bool
    {
        return $actor instanceof Model;
    }
}
