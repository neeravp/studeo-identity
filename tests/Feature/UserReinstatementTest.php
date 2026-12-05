<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ReinstateUserAction;
use Studeo\Identity\Events\UserReinstated;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserReinstatedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function reinstatementAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function reinstatementTarget(bool $withProfile = true, bool $suspended = false): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'reinst_target_'.$user->getKey(),
            'suspended_at' => $suspended ? '2026-01-01 10:00:00' : null,
        ]);
    }

    return $user;
}

it('reinstates a suspended user and clears the time', function () {
    $admin = reinstatementAdmin();
    $target = reinstatementTarget(suspended: true);

    app(ReinstateUserAction::class)($admin, $target);

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect($stored)->toBeNull();

    $profile = UserProfile::query()->where('user_id', $target->getKey())->first();
    expect($profile)->not->toBeNull();
    assert($profile instanceof UserProfile);
    expect($profile->isSuspended())->toBeFalse()
        ->and($profile->suspended_at)->toBeNull();
});

it('refuses to reinstate when the actor is not the global administrator', function () {
    Event::fake([UserReinstated::class]);
    Notification::fake();

    $nonAdmin = reinstatementTarget();
    $target = reinstatementTarget(suspended: true);

    expect(fn () => app(ReinstateUserAction::class)($nonAdmin, $target))
        ->toThrow(AuthorizationException::class);

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect(Carbon::parse($stored)->toDateTimeString())->toBe('2026-01-01 10:00:00');

    Event::assertNotDispatched(UserReinstated::class);
    Notification::assertNothingSent();
});

it('refuses to reinstate an administrator', function () {
    $admin = reinstatementAdmin();
    $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();

    /** @var HostUser $secondAdmin */
    $secondAdmin = HostUser::factory()->create();
    $adminRole->users()->attach($secondAdmin->getKey());
    UserProfile::query()->create([
        'user_id' => $secondAdmin->getKey(),
        'username' => 'second_admin_'.$secondAdmin->getKey(),
        'suspended_at' => '2026-01-01 10:00:00',
    ]);

    expect(fn () => app(ReinstateUserAction::class)($admin, $secondAdmin))
        ->toThrow(AuthorizationException::class);
});

it('refuses to reinstate oneself', function () {
    $admin = reinstatementAdmin();
    UserProfile::query()->create([
        'user_id' => $admin->getKey(),
        'username' => 'self_admin_'.$admin->getKey(),
        'suspended_at' => '2026-01-01 10:00:00',
    ]);

    expect(fn () => app(ReinstateUserAction::class)($admin, $admin))
        ->toThrow(AuthorizationException::class);
});

it('refuses to reinstate a user who is not suspended', function () {
    $admin = reinstatementAdmin();
    $target = reinstatementTarget(suspended: false);

    $caught = null;

    try {
        app(ReinstateUserAction::class)($admin, $target);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('user')
        ->and($caught->errors()['user'])->toContain('The user is not suspended.');
});

it('refuses to reinstate a user who has no profile and creates none', function () {
    $admin = reinstatementAdmin();
    $target = reinstatementTarget(withProfile: false);

    Event::fake([UserReinstated::class]);
    Notification::fake();

    $caught = null;

    try {
        app(ReinstateUserAction::class)($admin, $target);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('user')
        ->and($caught->errors()['user'])->toContain('The user is not suspended.');

    expect(DB::table('identity_user_profiles')->where('user_id', $target->getKey())->exists())->toBeFalse();

    Event::assertNotDispatched(UserReinstated::class);
    Notification::assertNothingSent();
});

it('dispatches UserReinstated with the ids and the reason after the change', function () {
    $admin = reinstatementAdmin();
    $target = reinstatementTarget(suspended: true);

    Event::fake([UserReinstated::class]);

    app(ReinstateUserAction::class)($admin, $target, 'Reinstatement approved');

    Event::assertDispatched(UserReinstated::class, function (UserReinstated $event) use ($target, $admin) {
        return $event->userId === $target->getKey()
            && $event->actorId === $admin->getAuthIdentifier()
            && $event->reason === 'Reinstatement approved';
    });

    $targetWithoutReason = reinstatementTarget(suspended: true);
    app(ReinstateUserAction::class)($admin, $targetWithoutReason, null);

    Event::assertDispatched(UserReinstated::class, function (UserReinstated $event) use ($targetWithoutReason, $admin) {
        return $event->userId === $targetWithoutReason->getKey()
            && $event->actorId === $admin->getAuthIdentifier()
            && $event->reason === null;
    });
});

it('queues the reinstatement mail to the user with the reason', function () {
    $admin = reinstatementAdmin();
    $target = reinstatementTarget(suspended: true);

    Notification::fake();

    app(ReinstateUserAction::class)($admin, $target, 'Reinstatement approved');

    Notification::assertSentTo(
        $target,
        UserReinstatedNotification::class,
        function ($notification) {
            return $notification instanceof ShouldQueue
                && $notification instanceof UserReinstatedNotification
                && $notification->reason === 'Reinstatement approved';
        }
    );

    $targetWithoutReason = reinstatementTarget(suspended: true);
    app(ReinstateUserAction::class)($admin, $targetWithoutReason, null);

    Notification::assertSentTo(
        $targetWithoutReason,
        UserReinstatedNotification::class,
        function ($notification) {
            return $notification instanceof ShouldQueue
                && $notification instanceof UserReinstatedNotification
                && $notification->reason === null;
        }
    );
});

it('refuses a reason longer than 500 characters and changes nothing', function () {
    $admin = reinstatementAdmin();
    $target = reinstatementTarget(suspended: true);

    Event::fake([UserReinstated::class]);
    Notification::fake();

    $caught = null;

    try {
        app(ReinstateUserAction::class)($admin, $target, str_repeat('a', 501));
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('reason');

    $stored = DB::table('identity_user_profiles')->where('user_id', $target->getKey())->value('suspended_at');
    expect(Carbon::parse($stored)->toDateTimeString())->toBe('2026-01-01 10:00:00');

    Event::assertNotDispatched(UserReinstated::class);
    Notification::assertNothingSent();
});
