<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * The limit of the availability checks, which tell whether a value is taken and so can be asked about by anyone who may call them: the named limiter
 * `identity.limiters.availability` with the rate of `identity.rate_limits.availability`, taken by `ActionLimit`.
 */
final class AvailabilityLimit
{
    public function __construct(
        private ActionLimit $limit,
    ) {}

    /**
     * Takes one attempt, or refuses the check with the exception that the limiter of a route throws.
     *
     * @throws ThrottleRequestsException
     */
    public function consume(): void
    {
        $this->limit->consume('availability');
    }
}
