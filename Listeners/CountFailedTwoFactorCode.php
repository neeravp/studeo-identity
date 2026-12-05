<?php

declare(strict_types=1);

namespace Studeo\Identity\Listeners;

use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Studeo\Identity\Support\PendingLogin;

final class CountFailedTwoFactorCode
{
    public function __construct(
        private PendingLogin $pendingLogin,
    ) {}

    public function handle(TwoFactorAuthenticationFailed $event): void
    {
        $this->pendingLogin->recordFailedCode(request()->session());
    }
}
