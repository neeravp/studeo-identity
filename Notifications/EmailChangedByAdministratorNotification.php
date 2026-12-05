<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class EmailChangedByAdministratorNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $oldEmail,
        public readonly string $newEmail,
    ) {}

    /**
     * @return list<string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(mixed $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Security notice: email address changed by an administrator'))
            ->line(__('An administrator changed the email address of your account from :old to :new.', ['old' => $this->oldEmail, 'new' => $this->newEmail]))
            ->line(__('You were signed out on every device. The new address must be verified. If you did not expect this change, contact support.'));
    }
}
