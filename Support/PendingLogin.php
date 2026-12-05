<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Session\Session;

/**
 * The state of a sign-in that has passed the password step and waits for the second factor.
 * Fortify keeps the user key and the remember flag in the session ("login.id", "login.remember");
 * this class adds the time the state started and the number of wrong codes, and ends all of it.
 */
final class PendingLogin
{
    public function exists(Session $session): bool
    {
        return $session->has('login.id');
    }

    public function start(Session $session): void
    {
        $session->put('login.started_at', now()->getTimestamp());
        $session->put('login.failed_codes', 0);
    }

    public function recordFailedCode(Session $session): void
    {
        $failedCodes = $this->failedCodes($session) + 1;
        $session->put('login.failed_codes', $failedCodes);

        if ($failedCodes >= config()->integer('identity.two_factor_challenge.max_failed_codes')) {
            $this->end($session);
        }
    }

    public function isExpired(Session $session): bool
    {
        $startedAt = $session->get('login.started_at');

        return ! is_int($startedAt)
            || now()->getTimestamp() - $startedAt > config()->integer('identity.two_factor_challenge.lifetime_seconds');
    }

    public function end(Session $session): void
    {
        $session->forget(['login.id', 'login.remember', 'login.started_at', 'login.failed_codes']);
    }

    private function failedCodes(Session $session): int
    {
        $failedCodes = $session->get('login.failed_codes');

        return is_int($failedCodes) ? $failedCodes : 0;
    }
}
