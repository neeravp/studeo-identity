<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class EmailChangeAppliedNotification extends Notification implements ShouldQueue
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
            ->subject(__('Security notice: email address changed'))
            ->line(__('The email address of your account was changed from :old to :new.', ['old' => $this->oldEmail, 'new' => $this->newEmail]))
            ->line(__('If you did not make this change, reset your password immediately and contact support.'));
    }
}
