<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

final class UsernameFormat
{
    public function __construct(
        private Repository $config,
    ) {}

    public function normalize(string $value): string
    {
        return strtolower(trim($value));
    }

    public function isReserved(string $candidate): bool
    {
        $reserved = (array) $this->requireConfig('identity.username.reserved');
        $lowerReserved = array_map(fn ($item) => strtolower((string) $item), array_values($reserved));

        return in_array(strtolower($candidate), $lowerReserved, true);
    }

    public function isValid(string $candidate): bool
    {
        $minLength = (int) $this->requireConfig('identity.username.min_length');
        $maxLength = (int) $this->requireConfig('identity.username.max_length');
        $pattern = (string) $this->requireConfig('identity.username.pattern');

        if (strlen($candidate) < $minLength) {
            return false;
        }

        if (strlen($candidate) > $maxLength) {
            return false;
        }

        if (preg_match($pattern, $candidate) !== 1) {
            return false;
        }

        return ! $this->isReserved($candidate);
    }

    private function requireConfig(string $key): mixed
    {
        if (! $this->config->has($key)) {
            throw new RuntimeException("Missing required configuration key [{$key}].");
        }

        return $this->config->get($key);
    }
}
