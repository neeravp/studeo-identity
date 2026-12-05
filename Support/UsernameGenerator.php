<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use RuntimeException;

final class UsernameGenerator
{
    private const int MAX_DRAWS = 10;

    public function __construct(
        private Repository $config,
        private UsernameFormat $format,
    ) {}

    public function generate(): string
    {
        $minLength = (int) $this->requireConfig('identity.username.min_length');

        for ($attempt = 0; $attempt < self::MAX_DRAWS; $attempt++) {
            $candidate = strtolower(Str::random($minLength));

            if ($this->format->isValid($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException(
            'Exceeded maximum draws attempting to generate username; check config keys identity.username.pattern and identity.username.reserved.'
        );
    }

    private function requireConfig(string $key): mixed
    {
        if (! $this->config->has($key)) {
            throw new RuntimeException("Missing required configuration key [{$key}].");
        }

        return $this->config->get($key);
    }
}
