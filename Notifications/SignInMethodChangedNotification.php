<?php

declare(strict_types=1);

namespace Studeo\Identity\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Studeo\Identity\Support\SignInMethodChange;

final class SignInMethodChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly SignInMethodChange $change,
        public readonly CarbonImmutable $changedAt,
        public readonly ?string $passkeyName = null,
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
            ->subject(__('Security notice: sign-in method changed'))
            ->line($this->change->describe($this->passkeyName))
            ->line(__('This happened at :time.', ['time' => $this->changedAt->toDateTimeString()]))
            ->line(__('If you did not do this, reset your password immediately, choose to remove your passkeys, and contact support.'));
    }
}
