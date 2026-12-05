<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Studeo\Identity\Events\DeletingAccount;
use Studeo\Identity\Exceptions\AccountDeletionVetoedException;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function deletingAccountCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

it('carries the user it was created for', function () {
    $user = deletingAccountCreateUser();
    $event = new DeletingAccount($user);

    expect($event->user)->toBe($user);
});

it('is not vetoed until a listener vetoes', function () {
    $user = deletingAccountCreateUser();
    $event = new DeletingAccount($user);

    expect($event->isVetoed())->toBeFalse()
        ->and($event->vetoReason())->toBeNull();
});

it('records the reason of a veto', function () {
    $user = deletingAccountCreateUser();
    $event = new DeletingAccount($user);

    $event->veto('Open invoices');

    expect($event->isVetoed())->toBeTrue()
        ->and($event->vetoReason())->toBe('Open invoices');
});

it('keeps the first reason when several listeners veto', function () {
    $user = deletingAccountCreateUser();
    $event = new DeletingAccount($user);

    $event->veto('First');
    $event->veto('Second');

    expect($event->vetoReason())->toBe('First');
});

it('lets a listener veto through the dispatcher', function () {
    $user = deletingAccountCreateUser();
    $deleting = new DeletingAccount($user);
    $firstCalled = false;

    Event::listen(DeletingAccount::class, function (DeletingAccount $event) use (&$firstCalled): void {
        $firstCalled = true;
    });

    Event::listen(DeletingAccount::class, function (DeletingAccount $event): void {
        $event->veto('Listener says no');
    });

    event($deleting);

    expect($firstCalled)->toBeTrue()
        ->and($deleting->isVetoed())->toBeTrue()
        ->and($deleting->vetoReason())->toBe('Listener says no');
});

it('builds the exception with the reason as its message and property', function () {
    $exception = new AccountDeletionVetoedException('Open invoices');

    expect($exception->getMessage())->toBe('Open invoices')
        ->and($exception->reason)->toBe('Open invoices');
});
