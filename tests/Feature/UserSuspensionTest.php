<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\SuspendUserAction;
use Studeo\Identity\Events\UserSuspended;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserSuspendedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function suspensionAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function suspensionTarget(bool $withProfile = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'susp_target_'.$user->getKey(),
        ]);
    }

    return $user;
}

it('suspends an ordinary user and records the time', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget();

    Carbon::setTestNow('2026-10-31 12:00:00');

    app(SuspendUserAction::class)($admin, $target);

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect(Carbon::parse($stored)->toDateTimeString())->toBe('2026-10-31 12:00:00');

    $profile = UserProfile::query()->where('user_id', $target->getKey())->first();
    expect($profile)->not->toBeNull();
    assert($profile instanceof UserProfile);
    expect($profile->isSuspended())->toBeTrue()
        ->and($profile->suspended_at?->toDateTimeString())->toBe('2026-10-31 12:00:00');
});

it('refuses to suspend when the actor is not the global administrator', function () {
    Event::fake([UserSuspended::class]);
    Notification::fake();

    $nonAdmin = suspensionTarget();
    $target = suspensionTarget();

    expect(fn () => app(SuspendUserAction::class)($nonAdmin, $target))
        ->toThrow(AuthorizationException::class);

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect($stored)->toBeNull();

    Event::assertNotDispatched(UserSuspended::class);
    Notification::assertNothingSent();
});

it('refuses to suspend an administrator', function () {
    $admin = suspensionAdmin();
    $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();

    /** @var HostUser $secondAdmin */
    $secondAdmin = HostUser::factory()->create();
    $adminRole->users()->attach($secondAdmin->getKey());
    UserProfile::query()->create([
        'user_id' => $secondAdmin->getKey(),
        'username' => 'second_admin_'.$secondAdmin->getKey(),
    ]);

    expect(fn () => app(SuspendUserAction::class)($admin, $secondAdmin))
        ->toThrow(AuthorizationException::class);
});

it('refuses to suspend oneself', function () {
    $admin = suspensionAdmin();
    UserProfile::query()->create([
        'user_id' => $admin->getKey(),
        'username' => 'self_admin_'.$admin->getKey(),
    ]);

    expect(fn () => app(SuspendUserAction::class)($admin, $admin))
        ->toThrow(AuthorizationException::class);
});

it('refuses to suspend a user who is already suspended and keeps the first time', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget();

    $firstTime = '2026-01-01 10:00:00';
    DB::table('identity_user_profiles')
        ->where('user_id', $target->getKey())
        ->update(['suspended_at' => $firstTime]);

    Carbon::setTestNow('2026-10-31 12:00:00');

    $caught = null;

    try {
        app(SuspendUserAction::class)($admin, $target);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('user')
        ->and($caught->errors()['user'])->toContain('The user is already suspended.');

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect(Carbon::parse($stored)->toDateTimeString())->toBe($firstTime);
});

it('suspends a user who has no profile by creating one', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget(withProfile: false);

    expect(DB::table('identity_user_profiles')->where('user_id', $target->getKey())->exists())->toBeFalse();

    Event::fake([UserSuspended::class]);
    Notification::fake();

    Carbon::setTestNow('2026-10-31 12:00:00');

    app(SuspendUserAction::class)($admin, $target);

    expect(DB::table('identity_user_profiles')->where('user_id', $target->getKey())->count())->toBe(1);

    $row = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->first();
    assert($row instanceof stdClass);
    expect($row->username)->not->toBeEmpty()
        ->and(Carbon::parse($row->suspended_at)->toDateTimeString())->toBe('2026-10-31 12:00:00');

    Event::assertDispatched(UserSuspended::class);
    Notification::assertSentTo($target, UserSuspendedNotification::class);
});

it('dispatches UserSuspended with the ids and the reason after the change', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget();

    Event::fake([UserSuspended::class]);

    app(SuspendUserAction::class)($admin, $target, 'Terms violation');

    Event::assertDispatched(UserSuspended::class, function (UserSuspended $event) use ($target, $admin) {
        return $event->userId === $target->getKey()
            && $event->actorId === $admin->getAuthIdentifier()
            && $event->reason === 'Terms violation';
    });

    $targetWithoutReason = suspensionTarget();
    app(SuspendUserAction::class)($admin, $targetWithoutReason, null);

    Event::assertDispatched(UserSuspended::class, function (UserSuspended $event) use ($targetWithoutReason, $admin) {
        return $event->userId === $targetWithoutReason->getKey()
            && $event->actorId === $admin->getAuthIdentifier()
            && $event->reason === null;
    });
});

it('queues the suspension mail to the user with the reason', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget();

    Notification::fake();

    app(SuspendUserAction::class)($admin, $target, 'Terms violation');

    Notification::assertSentTo(
        $target,
        UserSuspendedNotification::class,
        function ($notification) {
            return $notification instanceof ShouldQueue
                && $notification instanceof UserSuspendedNotification
                && $notification->reason === 'Terms violation';
        }
    );

    $targetWithoutReason = suspensionTarget();
    app(SuspendUserAction::class)($admin, $targetWithoutReason, null);

    Notification::assertSentTo(
        $targetWithoutReason,
        UserSuspendedNotification::class,
        function ($notification) {
            return $notification instanceof ShouldQueue
                && $notification instanceof UserSuspendedNotification
                && $notification->reason === null;
        }
    );
});

it('refuses a reason longer than 500 characters and changes nothing', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget();

    Event::fake([UserSuspended::class]);
    Notification::fake();

    $caught = null;

    try {
        app(SuspendUserAction::class)($admin, $target, str_repeat('a', 501));
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('reason');

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect($stored)->toBeNull();

    Event::assertNotDispatched(UserSuspended::class);
    Notification::assertNothingSent();
});

it('ends the sessions and clears the remember-me token of a suspended user', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $admin = suspensionAdmin();
        $target = suspensionTarget();
        $other = suspensionTarget();

        $target->setRememberToken('target-remember-token');
        $target->save();

        $other->setRememberToken('other-remember-token');
        $other->save();

        DB::table('sessions')->insert([
            [
                'id' => 'susp_session_target',
                'user_id' => $target->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'UserSuspensionTest',
                'payload' => 'payload',
                'last_activity' => time(),
            ],
            [
                'id' => 'susp_session_other',
                'user_id' => $other->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'UserSuspensionTest',
                'payload' => 'payload',
                'last_activity' => time(),
            ],
        ]);

        app(SuspendUserAction::class)($admin, $target);

        expect(DB::table('sessions')->where('user_id', $target->getKey())->exists())->toBeFalse()
            ->and(DB::table('sessions')->where('user_id', $other->getKey())->exists())->toBeTrue()
            ->and(DB::table('users')->where('id', $target->getKey())->value('remember_token'))->toBeNull()
            ->and(DB::table('users')->where('id', $other->getKey())->value('remember_token'))->toBe('other-remember-token');
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('deletes the open email change of the user and keeps the applied history and other users', function () {
    $admin = suspensionAdmin();
    $target = suspensionTarget();
    $other = suspensionTarget();

    $make = fn ($user, array $extra = []) => PendingEmailChange::create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'n'.uniqid().'@example.test',
        'old_email' => 'o@example.test',
        'requested_at' => now()->subDay(),
    ], $extra));

    $make($target);
    $make($target, ['confirmed_at' => now(), 'apply_after' => now()->addDay()]);
    $history = $make($target, ['applied_at' => now()->subHour()]);
    $otherOpen = $make($other);

    app(SuspendUserAction::class)($admin, $target);

    expect(PendingEmailChange::query()->forUser($target)->pluck('id')->all())->toBe([$history->id])
        ->and(PendingEmailChange::query()->whereKey($otherOpen->id)->exists())->toBeTrue();
});
