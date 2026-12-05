<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

final class PasswordConfirmation
{
    public function __construct(
        private Repository $config,
    ) {}

    public function middleware(): string
    {
        return "password.confirm:,{$this->timeout()}";
    }

    public function timeout(): int
    {
        $key = 'identity.confirmation_timeout';
        $timeout = $this->config->get($key);
        if (! is_int($timeout)) {
            throw new RuntimeException("Missing or invalid confirmation timeout configuration for [{$key}].");
        }

        return $timeout;
    }
}
