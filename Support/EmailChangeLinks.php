<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Support\Facades\URL;

final class EmailChangeLinks
{
    public function confirmWindowMinutes(): int
    {
        return (int) config('auth.verification.expire', 60);
    }

    public function confirmUrl(int $changeId): string
    {
        return URL::temporarySignedRoute(
            'identity.email-change.confirm',
            now()->addMinutes($this->confirmWindowMinutes()),
            ['change' => $changeId],
        );
    }

    public function cancelUrl(int $changeId): string
    {
        return URL::temporarySignedRoute(
            'identity.email-change.cancel',
            now()->addMinutes($this->confirmWindowMinutes() + (int) config('identity.email_change.cooling_off_hours') * 60 + 24 * 60),
            ['change' => $changeId],
        );
    }
}
