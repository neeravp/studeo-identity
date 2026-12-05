<?php

declare(strict_types=1);

namespace Studeo\Identity\Listeners;

use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Events\UsernameChanged;
use Studeo\Identity\Notifications\UsernameChangedNotification;

final class SendUsernameChangedNotification
{
    public function handle(UsernameChanged $event): void
    {
        $email = $event->user->getAttribute('email');

        if (! $this->hasValidEmail($email)) {
            return;
        }

        Notification::route('mail', $email)->notify(
            new UsernameChangedNotification($event->oldUsername, $event->newUsername)
        );
    }

    private function hasValidEmail(mixed $email): bool
    {
        return is_string($email) && $email !== '';
    }
}
