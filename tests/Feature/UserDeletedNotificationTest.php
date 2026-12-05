<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Studeo\Identity\Notifications\UserDeletedNotification;

function userDeletedNotificationNotifiable(): AnonymousNotifiable
{
    return new AnonymousNotifiable;
}

it('is queued and sent by mail only', function () {
    $notification = new UserDeletedNotification;

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification->via(userDeletedNotificationNotifiable()))->toBe(['mail']);
});

it('tells an administrator deletion by default', function () {
    $mail = (new UserDeletedNotification)->toMail(userDeletedNotificationNotifiable());

    expect($mail->subject)->toBe('Your account has been deleted')
        ->and($mail->introLines)->toContain('Your account has been deleted by an administrator.');
});

it('shows the reason of an administrator deletion', function () {
    $mail = (new UserDeletedNotification('Terms violated'))->toMail(userDeletedNotificationNotifiable());

    expect($mail->introLines)->toContain('Reason: Terms violated');
});

it('states the own deletion without naming an administrator', function () {
    $mail = (new UserDeletedNotification(byOwner: true))->toMail(userDeletedNotificationNotifiable());

    expect($mail->introLines)->toContain('Your account has been deleted at your own request.');

    foreach ($mail->introLines as $line) {
        expect($line)->not->toContain('by an administrator');
    }
});

it('tells the owner what to do when they did not ask for it', function () {
    $mail = (new UserDeletedNotification(byOwner: true))->toMail(userDeletedNotificationNotifiable());

    expect($mail->introLines)->toContain('If you did not request this, contact the site administrator.');
});

it('never shows a reason in the own-deletion variant', function () {
    $mail = (new UserDeletedNotification(reason: 'Account closed', byOwner: true))->toMail(userDeletedNotificationNotifiable());

    foreach ($mail->introLines as $line) {
        expect($line)->not->toStartWith('Reason:');
    }
});
