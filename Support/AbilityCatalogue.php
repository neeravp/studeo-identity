<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Closure;
use InvalidArgumentException;
use LogicException;

final class AbilityCatalogue
{
    /**
     * @var list<string>|null
     */
    private ?array $abilities = null;

    private bool $building = false;

    public function __construct(
        private AbilityRegistry $registry,
    ) {}

    /**
     * @return list<string>
     */
    public function all(): array
    {
        if ($this->abilities !== null) {
            return $this->abilities;
        }

        if ($this->building) {
            throw new LogicException('the catalogue cannot be used while it is being built');
        }

        $this->building = true;

        try {
            $this->abilities = $this->buildAbilities();
        } finally {
            $this->building = false;
        }

        return $this->abilities;
    }

    public function has(string $ability): bool
    {
        return in_array($ability, $this->all(), true);
    }

    /**
     * The domains of the abilities in the catalogue, in order.
     *
     * @return list<string>
     */
    public function domains(): array
    {
        $domains = [];

        foreach ($this->all() as $ability) {
            $domain = AbilityDomain::of($ability);

            if ($domain !== null) {
                $domains[$domain] = true;
            }
        }

        $names = array_map('strval', array_keys($domains));
        sort($names);

        return $names;
    }

    public function hasDomain(string $domain): bool
    {
        return in_array($domain, $this->domains(), true);
    }

    /**
     * @return list<string>
     */
    private function buildAbilities(): array
    {
        $collected = [];

        foreach ($this->registry->sources() as $source) {
            $this->collectFromSource($source, $collected);
        }

        $unique = array_values(array_unique($collected));
        sort($unique);

        return $unique;
    }

    /**
     * @param  array<string>|Closure(): mixed  $source
     * @param  list<string>  $collected
     */
    private function collectFromSource(array|Closure $source, array &$collected): void
    {
        if (is_array($source)) {
            $this->appendValidatedList($source, $collected);

            return;
        }

        $result = $source();
        $this->validateClosureResult($result);
        assert(is_array($result));

        $this->appendValidatedList($result, $collected);
    }

    /**
     * @param  array<mixed>  $list
     * @param  list<string>  $collected
     */
    private function appendValidatedList(array $list, array &$collected): void
    {
        foreach ($list as $ability) {
            assert(is_string($ability));
            $collected[] = $ability;
        }
    }

    private function validateClosureResult(mixed $result): void
    {
        if (! is_array($result)) {
            throw new InvalidArgumentException(
                'Ability catalogue source closure must return an array of ability strings.'
            );
        }

        foreach ($result as $item) {
            $this->validateClosureAbilityItem($item);
        }
    }

    private function validateClosureAbilityItem(mixed $item): void
    {
        if (! is_string($item)) {
            throw new InvalidArgumentException(
                'Ability catalogue source closure must return an array of strings.'
            );
        }

        if ($this->registry->isReserved($item)) {
            throw new InvalidArgumentException(
                "The ability [{$item}] returned by a source closure is reserved by Identity."
            );
        }

        if (! $this->registry->isValidName($item)) {
            throw new InvalidArgumentException(
                "The ability [{$item}] returned by a source closure is invalid."
            );
        }
    }
}
