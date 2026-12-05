<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class UserInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $token,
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
        $resetUrl = $this->buildResetUrl($notifiable);
        $expireMinutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        return (new MailMessage)
            ->subject(__('Invitation to join'))
            ->line(__('An account has been created for you.'))
            ->action(__('Set Password'), $resetUrl)
            ->line(__('This invitation link will expire in :count minutes.', ['count' => $expireMinutes]))
            ->line(__('If you did not expect this invitation, no further action is required.'));
    }

    private function buildResetUrl(mixed $notifiable): string
    {
        $email = $notifiable instanceof CanResetPassword
            ? $notifiable->getEmailForPasswordReset()
            : (string) ($notifiable->email ?? '');

        return url(route('password.reset', [
            'token' => $this->token,
            'email' => $email,
        ], false));
    }
}
