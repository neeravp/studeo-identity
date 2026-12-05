<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * The limit of an action that a frontend runs without passing the route that throttles it (a Livewire update request does not): it takes one attempt from
 * the NAMED limiter that the route of the same action uses (`identity.limiters.<logical name>`, for example `sensitive` or `password_change`, with the rate
 * of `identity.rate_limits.<logical name>`), keyed as that limiter keys a request: the signed-in user, or the address of the request.
 */
final class ActionLimit
{
    public function __construct(
        private CredentialRateLimiters $limiters,
    ) {}

    /**
     * Takes one attempt, or refuses the action with the exception that the limiter of a route throws.
     *
     * @throws ThrottleRequestsException
     */
    public function consume(string $logicalName): void
    {
        $name = $this->limiters->name($logicalName);
        $limit = $this->limitOf($name);
        $key = "{$name}:{$limit->key}";

        if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        RateLimiter::hit($key, $limit->decaySeconds);
    }

    private function limitOf(string $name): Limit
    {
        $callback = RateLimiter::limiter($name) ?? throw new RuntimeException("The limiter [{$name}] is not registered.");
        $limit = $callback(request());

        return $limit instanceof Limit ? $limit : throw new RuntimeException("The limiter [{$name}] must give one limit.");
    }
}
