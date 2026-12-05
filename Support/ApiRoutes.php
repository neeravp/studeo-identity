<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * What the routes that answer JSON share: the path prefix, the guard and the password confirmation.
 */
final class ApiRoutes
{
    public function __construct(
        private Repository $config,
        private PasswordConfirmation $confirmation,
    ) {}

    public function prefix(): string
    {
        $prefix = $this->config->get('identity.api.prefix');

        if (! is_string($prefix) || trim($prefix, '/') === '') {
            throw new InvalidArgumentException('Configuration key [identity.api.prefix] must be a non-empty string.');
        }

        return trim($prefix, '/');
    }

    public function guard(): string
    {
        $guard = $this->config->get('identity.api.guard');

        if ($guard === null) {
            return (string) $this->config->get('fortify.guard');
        }

        if (! is_string($guard) || $guard === '') {
            throw new InvalidArgumentException('Configuration key [identity.api.guard] must be null or a non-empty string.');
        }

        return $guard;
    }

    /**
     * The password confirmation of an API route: the same time limit as the web routes, answered with 423 when the request has no session.
     */
    public function confirmation(): string
    {
        return 'identity.confirm:'.$this->confirmation->timeout();
    }
}
