<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class UserDeletedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?string $reason = null,
        public readonly bool $byOwner = false,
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
        $mail = (new MailMessage)->subject(__('Your account has been deleted'));

        if ($this->byOwner) {
            return $this->buildOwnerMail($mail);
        }

        return $this->buildAdministratorMail($mail);
    }

    private function buildOwnerMail(MailMessage $mail): MailMessage
    {
        return $mail
            ->line(__('Your account has been deleted at your own request.'))
            ->line(__('If you did not request this, contact the site administrator.'));
    }

    private function buildAdministratorMail(MailMessage $mail): MailMessage
    {
        $mail->line(__('Your account has been deleted by an administrator.'));

        if ($this->reason !== null) {
            $mail->line(__('Reason: :reason', ['reason' => $this->reason]));
        }

        return $mail;
    }
}
