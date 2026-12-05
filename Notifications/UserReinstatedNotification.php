<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class UserReinstatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?string $reason = null,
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
        $mail = (new MailMessage)
            ->subject(__('Your account has been reinstated'))
            ->line(__('Your account suspension has been lifted.'));

        if ($this->reason !== null) {
            $mail->line(__('Reason: :reason', ['reason' => $this->reason]));
        }

        return $mail;
    }
}
