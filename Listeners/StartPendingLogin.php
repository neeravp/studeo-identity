<?php

declare(strict_types=1);

namespace Studeo\Identity\Listeners;

use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Studeo\Identity\Support\PendingLogin;

final class StartPendingLogin
{
    public function __construct(
        private PendingLogin $pendingLogin,
    ) {}

    public function handle(TwoFactorAuthenticationChallenged $event): void
    {
        $this->pendingLogin->start(request()->session());
    }
}
