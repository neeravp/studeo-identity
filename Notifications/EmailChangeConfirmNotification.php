<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class EmailChangeConfirmNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $confirmUrl,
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
            ->subject(__('Confirm your new email address'))
            ->line(__('A change of the email address of your account to this address was requested.'))
            ->action(__('Confirm email address'), $this->confirmUrl)
            ->line(__('If you did not expect this message, no further action is required.'));
    }
}
