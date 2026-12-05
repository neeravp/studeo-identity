<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class UsernameChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $oldUsername,
        public readonly string $newUsername,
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
            ->subject(__('Security notice: username changed'))
            ->line(__('The username of your account was changed from :old to :new.', [
                'old' => $this->oldUsername,
                'new' => $this->newUsername,
            ]))
            ->line(__('If you did not make this change, please reset your password immediately and contact support.'));
    }
}
