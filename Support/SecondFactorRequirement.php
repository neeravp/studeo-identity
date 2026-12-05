<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * Who must enrol a second factor. The key is false (nobody), 'admins' (the owner, every global admin and
 * every domain admin) or true (everybody); anything else throws, because a typo
 * would otherwise switch an enforcement off silently.
 */
final class SecondFactorRequirement
{
    private const string KEY = 'identity.require_second_factor';

    public function __construct(
        private Repository $config,
    ) {}

    public function scope(): SecondFactorScope
    {
        $required = $this->config->get(self::KEY);

        return match (true) {
            $required === false => SecondFactorScope::Nobody,
            $required === true => SecondFactorScope::Everybody,
            $required === 'admins' => SecondFactorScope::Admins,
            default => throw new RuntimeException('Configuration key ['.self::KEY."] must be false, 'admins' or true."),
        };
    }
}
