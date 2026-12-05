<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Tier;

/**
 * THE ONE RULE of the role hierarchy: an actor manages a user only when the highest tier of the
 * target is strictly below the actor's; a peer is never managed. The rank of a user is the highest
 * rank among the roles held: the owner role 3, a role of tier global admin 2, domain admin 1,
 * ordinary 0. Every policy that asks "may this actor manage that user or role" asks this class.
 */
final class RoleHierarchy
{
    public const int OWNER_RANK = 3;

    public function __construct(
        private OwnerRole $ownerRole,
    ) {}

    public function rank(Authenticatable|Model $user): int
    {
        return $this->standing($user)['rank'];
    }

    /**
     * The rank of a user and the domains of their domain admin roles, from one read of their roles.
     *
     * @return array{rank: int, domains: list<string>}
     */
    public function standing(Authenticatable|Model $user): array
    {
        $roles = $user instanceof Model ? Role::heldRolesOf($user) : new Collection;

        return ['rank' => $this->highestRank($roles), 'domains' => $this->domainNames($roles)];
    }

    public function rankOfRole(Role $role): int
    {
        return $role->slug === $this->ownerSlug() ? self::OWNER_RANK : $role->tier->rank();
    }

    public function isOwner(Authenticatable|Model $user): bool
    {
        return $this->rank($user) === self::OWNER_RANK;
    }

    public function manages(Authenticatable|Model $actor, Authenticatable|Model $target): bool
    {
        return $this->rank($actor) > $this->rank($target);
    }

    /**
     * The domains of the roles of tier domain admin that a user holds, in order.
     *
     * @return list<string>
     */
    public function domainsOf(Authenticatable|Model $user): array
    {
        return $this->standing($user)['domains'];
    }

    /**
     * May the actor read or change the roles of the target: a Domain Admin or above, over a user
     * strictly below. The Owner reaches every user, themselves included: the Owner has no peer.
     */
    public function mayReach(Authenticatable|Model $actor, Authenticatable|Model $target): bool
    {
        return $this->reaches($this->rank($actor), $this->rank($target));
    }

    /**
     * Role definition is for the Owner and the Global Admin, and only of a tier below their own: a
     * Global Admin does not define a role of tier global admin.
     */
    public function mayDefine(Authenticatable $actor, Tier $tier): bool
    {
        return $this->definesBelow($this->rank($actor), $tier);
    }

    /**
     * A tier that is not one is left to the validation of the input.
     *
     * @throws AuthorizationException
     */
    public function ensureMayDefineTier(Authenticatable $actor, ?Tier $tier): void
    {
        if ($tier === null) {
            return;
        }

        if (! $this->mayDefine($actor, $tier)) {
            throw new AuthorizationException;
        }
    }

    /**
     * The actor may define the tier the role has now and, when it changes, the tier it gets.
     *
     * @throws AuthorizationException
     */
    public function ensureMayDefine(Authenticatable $actor, Role $role, ?Tier $newTier = null): void
    {
        $this->ensureMayDefineTier($actor, $role->tier);
        $this->ensureMayDefineTier($actor, $newTier);
    }

    /**
     * Every role is one that the actor may give: a role of `Role::assignableBy`.
     *
     * @param  list<string>  $slugs
     *
     * @throws AuthorizationException
     */
    public function ensureMayGive(Authenticatable $actor, array $slugs): void
    {
        $assignable = $actor instanceof Model ? Role::query()->assignableBy($actor)->pluck('slug')->all() : [];

        foreach ($slugs as $slug) {
            $this->ensureListed($slug, $assignable);
        }
    }

    /**
     * A sync of the roles of a user: the user is one the actor reaches, and every role that the
     * sync names is one the actor may give. The owner role is never synced. A role that the sync
     * takes away needs no check of its own: the actor reaches the user, so the user holds no role of
     * a rank at or above the actor's except the owner role, which a sync leaves alone.
     *
     * @param  list<string>  $targetSlugs
     *
     * @throws AuthorizationException
     */
    public function ensureMayChangeRoles(Authenticatable $actor, Model $user, array $targetSlugs): void
    {
        if (! $this->mayReach($actor, $user)) {
            throw new AuthorizationException;
        }

        $this->ensureMayGive($actor, $this->withoutOwnerRole($targetSlugs));
    }

    public function ownerSlug(): ?string
    {
        try {
            return $this->ownerRole->slug();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function withoutOwnerRole(array $slugs): array
    {
        return array_values(array_filter($slugs, fn (string $slug): bool => $slug !== $this->ownerSlug()));
    }

    /**
     * @param  array<int, mixed>  $assignable
     */
    private function ensureListed(string $slug, array $assignable): void
    {
        if (! in_array($slug, $assignable, true)) {
            throw new AuthorizationException;
        }
    }

    private function reaches(int $rank, int $targetRank): bool
    {
        return $rank >= Tier::DomainAdmin->rank() && ($rank === self::OWNER_RANK || $rank > $targetRank);
    }

    private function definesBelow(int $rank, Tier $tier): bool
    {
        return $rank >= Tier::GlobalAdmin->rank() && $tier->rank() < $rank;
    }

    /**
     * @param  Collection<int, Role>  $roles
     */
    private function highestRank(Collection $roles): int
    {
        return (int) $roles->map(fn (Role $role): int => $this->rankOfRole($role))->max();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<string>
     */
    private function domainNames(Collection $roles): array
    {
        /** @var list<string> $names */
        $names = $roles
            ->map(fn (Role $role): ?string => $role->tier === Tier::DomainAdmin ? $role->domain : null)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $names;
    }
}
