<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Actions\DeleteAccountAction;
use Studeo\Identity\Events\DeletingAccount;
use Studeo\Identity\Events\UserDeleted;
use Studeo\Identity\Exceptions\AccountDeletionVetoedException;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserDeletedNotification;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Throwable;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function deleteAccountUser(bool $withProfile = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'del_acc_'.$user->getKey(),
        ]);
    }

    return $user;
}

it('deletes the signed-in user and removes the profile, the role rows and the passkeys', function () {
    $user = deleteAccountUser();

    $editor = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $editor->users()->attach($user->getKey());

    DB::table('passkeys')->insert([
        'user_id' => $user->getKey(),
        'name' => 'Deletion Test Key',
        'credential_id' => 'cred-del-'.uniqid(),
        'credential' => json_encode(['dummy' => 'value']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('identity_role_user')->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('passkeys')->where('user_id', $user->getKey())->exists())->toBeTrue();

    app(DeleteAccountAction::class)($user, $user);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('identity_role_user')->where('user_id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('passkeys')->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('refuses to delete another user and changes nothing', function () {
    Event::fake([UserDeleted::class]);
    Notification::fake();

    $actor = deleteAccountUser();
    $target = deleteAccountUser();

    expect(fn () => app(DeleteAccountAction::class)($actor, $target))
        ->toThrow(AuthorizationException::class);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeTrue()
        ->and(DB::table('identity_user_profiles')->where('user_id', $target->getKey())->exists())->toBeTrue();

    Event::assertNotDispatched(UserDeleted::class);
    Notification::assertNothingSent();
});

it('refuses the only holder of the owner role and changes nothing', function () {
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = deleteAccountUser();
    $role->users()->attach($user->getKey());

    Event::fake([UserDeleted::class]);
    Notification::fake();

    expect(fn () => app(DeleteAccountAction::class)($user, $user))
        ->toThrow(LastOwnerException::class);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeTrue();

    Event::assertNotDispatched(UserDeleted::class);
    Notification::assertNothingSent();
});

it('lets a holder of the owner role delete their account when another user holds it too', function () {
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = deleteAccountUser();
    $other = deleteAccountUser();

    $role->users()->attach($user->getKey());
    $role->users()->attach($other->getKey());

    app(DeleteAccountAction::class)($user, $user);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('users')->where('id', $other->getKey())->exists())->toBeTrue()
        ->and($other->refresh()->hasRole('admin'))->toBeTrue();
});

it('reserves the username of the deleted user for the configured number of days', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    config()->set('identity.username.reservation_days', 45);

    $user = deleteAccountUser();
    $username = (string) $user->profile?->username;

    app(DeleteAccountAction::class)($user, $user);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeFalse();

    $row = DB::table(Tables::name('username_reservations'))->where('username', $username)->first();

    expect($row)->not->toBeNull();
    assert($row !== null);
    expect($row->reserved_by_user_id)->toBe((string) $user->getKey())
        ->and(Carbon::parse((string) $row->reserved_until)->equalTo(now()->addDays(45)))->toBeTrue();
});

it('deletes a user without a profile row and reserves nothing', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');

    $user = deleteAccountUser(false);

    expect($user->profile)->toBeNull();

    app(DeleteAccountAction::class)($user, $user);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table(Tables::name('username_reservations'))->count())->toBe(0);
});

it('ends the sessions of the user on the database driver and keeps those of others', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = deleteAccountUser();
        $other = deleteAccountUser();

        DB::table('sessions')->insert([
            [
                'id' => 'del_acc_session_user',
                'user_id' => $user->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'DeleteAccountActionTest',
                'payload' => 'payload',
                'last_activity' => time(),
            ],
            [
                'id' => 'del_acc_session_other',
                'user_id' => $other->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'DeleteAccountActionTest',
                'payload' => 'payload',
                'last_activity' => time(),
            ],
        ]);

        app(DeleteAccountAction::class)($user, $user);

        expect(DB::table('sessions')->where('user_id', $user->getKey())->exists())->toBeFalse()
            ->and(DB::table('sessions')->where('user_id', $other->getKey())->exists())->toBeTrue();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('dispatches UserDeleted with the user as actor, no reason and the address read before the deletion', function () {
    $user = deleteAccountUser();
    $userEmail = (string) $user->getAttribute('email');

    Event::fake([UserDeleted::class]);

    app(DeleteAccountAction::class)($user, $user);

    Event::assertDispatched(UserDeleted::class, function (UserDeleted $event) use ($user, $userEmail): bool {
        return $event->userId === $user->getKey()
            && $event->actorId === $user->getAuthIdentifier()
            && $event->userEmail === $userEmail
            && $event->reason === null;
    });
});

it('queues the own-deletion mail to the address read before the deletion', function () {
    $user = deleteAccountUser();
    $userEmail = (string) $user->getAttribute('email');

    Notification::fake();

    app(DeleteAccountAction::class)($user, $user);

    Notification::assertSentOnDemand(
        UserDeletedNotification::class,
        function (mixed $notification, array $channels, mixed $notifiable) use ($userEmail): bool {
            return in_array('mail', $channels, true)
                && $notification instanceof ShouldQueue
                && $notification instanceof UserDeletedNotification
                && $notification->reason === null
                && $notification->byOwner === true
                && $notifiable instanceof AnonymousNotifiable
                && $notifiable->routes['mail'] === $userEmail;
        }
    );
});

it('dispatches DeletingAccount with the user before anything is deleted', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = deleteAccountUser();
        $username = (string) $user->profile?->username;

        $editor = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
        $editor->users()->attach($user->getKey());

        DB::table('passkeys')->insert([
            'user_id' => $user->getKey(),
            'name' => 'Deletion Test Key',
            'credential_id' => 'cred-del-'.uniqid(),
            'credential' => json_encode(['dummy' => 'value']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sessions')->insert([
            'id' => 'del_acc_session_order_test',
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'DeleteAccountActionTest',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);

        $recorded = null;

        Event::listen(DeletingAccount::class, function (DeletingAccount $event) use (&$recorded, $username): void {
            $recorded = [
                'userKey' => $event->user->getKey(),
                'userExists' => DB::table('users')->where('id', $event->user->getKey())->exists(),
                'profileExists' => DB::table('identity_user_profiles')->where('user_id', $event->user->getKey())->exists(),
                'passkeyExists' => DB::table('passkeys')->where('user_id', $event->user->getKey())->exists(),
                'sessionExists' => DB::table('sessions')->where('user_id', $event->user->getKey())->exists(),
                'reservationExists' => DB::table(Tables::name('username_reservations'))->where('username', $username)->exists(),
            ];
        });

        app(DeleteAccountAction::class)($user, $user);

        expect($recorded)->not->toBeNull();
        assert(is_array($recorded));
        expect($recorded['userKey'])->toBe($user->getKey())
            ->and($recorded['userExists'])->toBeTrue()
            ->and($recorded['profileExists'])->toBeTrue()
            ->and($recorded['passkeyExists'])->toBeTrue()
            ->and($recorded['sessionExists'])->toBeTrue()
            ->and($recorded['reservationExists'])->toBeFalse();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('does not dispatch DeletingAccount when the guard refuses', function () {
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = deleteAccountUser();
    $role->users()->attach($user->getKey());

    $calls = 0;
    Event::listen(DeletingAccount::class, function (DeletingAccount $event) use (&$calls): void {
        $calls++;
    });

    expect(fn () => app(DeleteAccountAction::class)($user, $user))
        ->toThrow(LastOwnerException::class);

    expect($calls)->toBe(0);
});

it('stops everything when a listener vetoes and reports the reason', function () {
    $user = deleteAccountUser();
    $username = (string) $user->profile?->username;

    DB::table('passkeys')->insert([
        'user_id' => $user->getKey(),
        'name' => 'Deletion Test Key',
        'credential_id' => 'cred-del-'.uniqid(),
        'credential' => json_encode(['dummy' => 'value']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Event::listen(DeletingAccount::class, function (DeletingAccount $event): void {
        $event->veto('Open invoices');
    });

    Event::fake([UserDeleted::class]);
    Notification::fake();

    $thrown = null;
    try {
        app(DeleteAccountAction::class)($user, $user);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(AccountDeletionVetoedException::class);
    assert($thrown instanceof AccountDeletionVetoedException);
    expect($thrown->reason)->toBe('Open invoices');

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('passkeys')->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table(Tables::name('username_reservations'))->where('username', $username)->exists())->toBeFalse();

    Event::assertNotDispatched(UserDeleted::class);
    Notification::assertNothingSent();
});
