<?php

declare(strict_types=1);

namespace Studeo\Identity\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Actions\ApplyEmailChangeAction;
use Studeo\Identity\Models\PendingEmailChange;

final class ApplyDueEmailChangeOnLogin
{
    public function __construct(
        private ApplyEmailChangeAction $applyEmailChange,
    ) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof Model) {
            $this->applyDueChangeOf($event->user);
        }
    }

    private function applyDueChangeOf(Model $user): void
    {
        $changeId = PendingEmailChange::query()->forUser($user)->due()->value('id');

        if ($changeId === null) {
            return;
        }

        ($this->applyEmailChange)($changeId);
        $user->refresh();
    }
}
