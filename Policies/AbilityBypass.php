<?php

declare(strict_types=1);

namespace Studeo\Identity\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityDomain;
use Studeo\Identity\Support\Tier;

final class AbilityBypass
{
    /**
     * @var array<string, array{rank: int, domains: list<string>}>
     */
    private array $standings = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $mappedAbilities = [];

    public function __construct(
        private AbilityCatalogue $catalogue,
        private RoleHierarchy $tiers,
    ) {}

    public function __invoke(Authenticatable $user, string $ability): ?bool
    {
        if ($this->isReserved($ability)) {
            return null;
        }

        return $this->evaluateEligibleUser($user, $ability);
    }

    public function flush(): void
    {
        $this->standings = [];
        $this->mappedAbilities = [];
    }

    private function evaluateEligibleUser(Authenticatable $user, string $ability): ?bool
    {
        if (! $this->isEloquentUser($user)) {
            return null;
        }

        /** @var Model $user */
        return $this->evaluateAuthority($user, $ability);
    }

    private function evaluateAuthority(Model $user, string $ability): ?bool
    {
        return $this->grants($user, $ability) ? true : null;
    }

    private function grants(Model $user, string $ability): bool
    {
        return $this->isAdministrator($user)
            || $this->isAbilityOfTheDomainOfAdmin($user, $ability)
            || $this->isMappedAbility($user, $ability);
    }

    private function isAbilityOfTheDomainOfAdmin(Model $user, string $ability): bool
    {
        return in_array(AbilityDomain::of($ability), $this->standing($user)['domains'], true);
    }

    private function isReserved(string $ability): bool
    {
        return str_starts_with(strtolower($ability), 'identity.');
    }

    private function isEloquentUser(Authenticatable $user): bool
    {
        return $user instanceof Model;
    }

    private function isAdministrator(Model $user): bool
    {
        return $this->standing($user)['rank'] >= Tier::GlobalAdmin->rank();
    }

    /**
     * @return array{rank: int, domains: list<string>}
     */
    private function standing(Model $user): array
    {
        return $this->standings[(string) $user->getKey()] ??= $this->tiers->standing($user);
    }

    private function isMappedAbility(Model $user, string $ability): bool
    {
        return $this->userMapsAbility($user, $ability) && $this->catalogue->has($ability);
    }

    private function userMapsAbility(Model $user, string $ability): bool
    {
        $mapped = $this->resolveMappedAbilities($user);

        return isset($mapped[$ability]);
    }

    /**
     * @return array<string, true>
     */
    private function resolveMappedAbilities(Model $user): array
    {
        $key = (string) $user->getKey();

        if (! array_key_exists($key, $this->mappedAbilities)) {
            $this->mappedAbilities[$key] = $this->queryMappedAbilities($user);
        }

        return $this->mappedAbilities[$key];
    }

    /**
     * @return array<string, true>
     */
    private function queryMappedAbilities(Model $user): array
    {
        $abilities = RoleAbility::query()
            ->whereIn('role_id', Role::query()->select('id')->whereHas('users', fn (Builder $q) => $q->whereKey($user->getKey())))
            ->pluck('ability')
            ->all();

        return array_fill_keys($abilities, true);
    }
}
