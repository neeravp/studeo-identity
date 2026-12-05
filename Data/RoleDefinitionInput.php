<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class RoleDefinitionInput extends InputData
{
    /**
     * @param  list<string>  $abilities
     */
    protected function __construct(
        public mixed $slug,
        public mixed $name,
        public mixed $description = null,
        public array $abilities = [],
        public mixed $tier = null,
        public mixed $domain = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            slug: $payload['slug'] ?? null,
            name: $payload['name'] ?? null,
            description: $payload['description'] ?? null,
            abilities: self::extractAbilities($payload),
            tier: $payload['tier'] ?? null,
            domain: $payload['domain'] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function extractAbilities(array $payload): array
    {
        $raw = $payload['abilities'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        return self::filterStringAbilities($raw);
    }

    /**
     * @param  array<mixed>  $abilities
     * @return list<string>
     */
    private static function filterStringAbilities(array $abilities): array
    {
        $strings = [];

        foreach ($abilities as $ability) {
            self::appendIfString($ability, $strings);
        }

        return $strings;
    }

    /**
     * @param  list<string>  $strings
     */
    private static function appendIfString(mixed $ability, array &$strings): void
    {
        if (is_string($ability)) {
            $strings[] = $ability;
        }
    }
}
