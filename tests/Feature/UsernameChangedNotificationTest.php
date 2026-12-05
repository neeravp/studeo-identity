<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Actions\UpdateUsernameAction;
use Studeo\Identity\Events\UsernameChanged;
use Studeo\Identity\Listeners\SendUsernameChangedNotification;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UsernameChangedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
    config()->set('identity.username.min_length', 5);
    config()->set('identity.username.max_length', 20);
    config()->set('identity.username.pattern', '/^[a-z0-9_-]+$/');
    config()->set('identity.username.reserved', ['admin']);
    config()->set('identity.username.cooldown_days', 5);
    config()->set('identity.username.reservation_days', 7);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return list<mixed>
 */
function usernameChangedMailLines(MailMessage $mail): array
{
    return array_values($mail->introLines);
}

it('sends the notification to the email address of the user when the username changed', function () {
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'name' => 'A User',
        'email' => 'user@example.com',
    ]);

    event(new UsernameChanged($user, 'old_name', 'new_name'));

    Notification::assertSentOnDemand(
        UsernameChangedNotification::class,
        function (UsernameChangedNotification $notification, array $channels, $notifiable) use ($user) {
            return $notifiable->routes['mail'] === $user->email
                && $notification->oldUsername === 'old_name'
                && $notification->newUsername === 'new_name';
        }
    );
});

it('queues the notification', function () {
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => 'user@example.com',
    ]);

    event(new UsernameChanged($user, 'old_name', 'new_name'));

    Notification::assertSentOnDemand(
        UsernameChangedNotification::class,
        function ($notification) {
            return $notification instanceof ShouldQueue;
        }
    );
});

it('sends nothing when the user has no email address', function () {
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->make();
    $user->setAttribute('email', null);

    (new SendUsernameChangedNotification)->handle(new UsernameChanged($user, 'old_name', 'new_name'));

    Notification::assertNothingSent();
});

it('names the old and the new username in the mail and tells the user to reset the password', function () {
    $notification = new UsernameChangedNotification('old_name', 'new_name');
    $mail = $notification->toMail(new HostUser);

    $subject = $mail->subject;
    $lines = usernameChangedMailLines($mail);

    expect($subject)->toBe('Security notice: username changed');

    $content = implode(' ', array_merge([$subject], array_map(fn ($line) => (string) $line, $lines)));

    expect($content)->toContain('old_name')
        ->and($content)->toContain('new_name')
        ->and($content)->toContain('reset your password immediately and contact support')
        ->and($content)->not->toContain('password123')
        ->and($content)->not->toContain('secret');
});

it('sends the notification when the user changes the username through the Action', function () {
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'name' => 'Test User',
        'email' => 'user@example.com',
    ]);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'old_name',
    ]);

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'new_name');

    Notification::assertSentOnDemand(
        UsernameChangedNotification::class,
        function (UsernameChangedNotification $notification, array $channels, $notifiable) use ($user) {
            return $notifiable->routes['mail'] === $user->email;
        }
    );
});
