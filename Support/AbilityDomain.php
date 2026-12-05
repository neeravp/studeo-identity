<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * The domain of an ability: the first segment after an optional `app.` prefix, when at least one
 * more segment follows. `forum.channel.create` and `app.forum.export` are both of the domain
 * `forum`. `app` and `identity` are no domains.
 */
final class AbilityDomain
{
    private const string PATTERN = '/^(?:app\.)?([a-z0-9][a-z0-9_-]*)\./';

    private const array RESERVED = ['app', 'identity'];

    public static function of(string $ability): ?string
    {
        if (preg_match(self::PATTERN, $ability, $matches) !== 1) {
            return null;
        }

        return in_array($matches[1], self::RESERVED, true) ? null : $matches[1];
    }

    /**
     * A role with no domain may map any ability; a role with a domain only the abilities of that domain.
     */
    public static function fits(?string $roleDomain, string $ability): bool
    {
        return $roleDomain === null || self::of($ability) === $roleDomain;
    }
}
