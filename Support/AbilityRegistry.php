<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Closure;
use InvalidArgumentException;

final class AbilityRegistry
{
    /**
     * @var list<array<string>|Closure(): mixed>
     */
    private array $sources = [];

    /**
     * @param  array<string>|Closure(): mixed  $abilities
     */
    public function register(array|Closure $abilities): void
    {
        if (is_array($abilities)) {
            $this->validateAbilitiesList($abilities);
        }

        $this->sources[] = $abilities;
    }

    /**
     * @return list<array<string>|Closure(): mixed>
     */
    public function sources(): array
    {
        return $this->sources;
    }

    public function isValidName(string $ability): bool
    {
        return $this->isWithinLengthBounds($ability) && $this->matchesNamePattern($ability);
    }

    public function isReserved(string $ability): bool
    {
        return str_starts_with($ability, 'identity.');
    }

    /**
     * @param  array<string>  $abilities
     */
    private function validateAbilitiesList(array $abilities): void
    {
        foreach ($abilities as $ability) {
            $this->validateAbilityName($ability);
        }
    }

    private function validateAbilityName(string $ability): void
    {
        if ($this->isReserved($ability)) {
            throw new InvalidArgumentException(
                "The ability [{$ability}] is reserved by Identity."
            );
        }

        if (! $this->isValidName($ability)) {
            throw new InvalidArgumentException(
                "The ability name [{$ability}] is invalid."
            );
        }
    }

    private function isWithinLengthBounds(string $ability): bool
    {
        return $ability !== '' && strlen($ability) <= 255;
    }

    private function matchesNamePattern(string $ability): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_.:-]*$/', $ability) === 1;
    }
}
