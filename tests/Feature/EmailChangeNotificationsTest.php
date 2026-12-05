<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Studeo\Identity\Notifications\EmailChangeAppliedNotification;
use Studeo\Identity\Notifications\EmailChangeConfirmNotification;
use Studeo\Identity\Notifications\EmailChangeRequestedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('builds the confirm notification with the action URL and queueing', function () {
    $notification = new EmailChangeConfirmNotification('https://example.com/confirm');

    expect($notification)->toBeInstanceOf(ShouldQueue::class);

    $mail = $notification->toMail(new HostUser);
    expect($mail->actionUrl)->toBe('https://example.com/confirm');
});

it('builds the requested notification with the action URL, new email and queueing', function () {
    $notification = new EmailChangeRequestedNotification('new@example.com', 'https://example.com/cancel');

    expect($notification)->toBeInstanceOf(ShouldQueue::class);

    $mail = $notification->toMail(new HostUser);
    expect($mail->actionUrl)->toBe('https://example.com/cancel');

    $lines = implode(' ', array_map(fn ($line) => (string) $line, $mail->introLines));
    expect($lines)->toContain('new@example.com');
});

it('builds the applied notification with old and new email and queueing', function () {
    $notification = new EmailChangeAppliedNotification('old@example.com', 'new@example.com');

    expect($notification)->toBeInstanceOf(ShouldQueue::class);

    $mail = $notification->toMail(new HostUser);
    expect($mail->subject)->toBe('Security notice: email address changed');

    $lines = implode(' ', array_map(fn ($line) => (string) $line, $mail->introLines));
    expect($lines)->toContain('old@example.com')
        ->and($lines)->toContain('new@example.com');
});
