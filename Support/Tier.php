<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * The tier of a role. The owner is not a value: the owner is the holder of the role that
 * `identity.owner_role` names, and ranks above every tier.
 */
enum Tier: string
{
    case GlobalAdmin = 'global_admin';
    case DomainAdmin = 'domain_admin';
    case Ordinary = 'ordinary';

    public function rank(): int
    {
        return match ($this) {
            self::GlobalAdmin => 2,
            self::DomainAdmin => 1,
            self::Ordinary => 0,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $tier): string => $tier->value, self::cases());
    }
}
