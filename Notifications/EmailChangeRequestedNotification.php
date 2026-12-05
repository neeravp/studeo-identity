<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class EmailChangeRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $newEmail,
        public readonly string $cancelUrl,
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
            ->subject(__('Security notice: email address change requested'))
            ->line(__('A change of the email address of your account to :new was requested.', ['new' => $this->newEmail]))
            ->line(__('If you did not make this request, cancel it now. The change does not happen until you have had time to do so.'))
            ->action(__('Cancel the change'), $this->cancelUrl)
            ->line(__('Cancelling signs out every device and sends you a link to reset your password.'));
    }
}
