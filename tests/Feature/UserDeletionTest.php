<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\DeleteUserAction;
use Studeo\Identity\Events\UserDeleted;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserDeletedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function deletionAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function deletionTarget(bool $withProfile = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'del_target_'.$user->getKey(),
        ]);
    }

    return $user;
}

it('deletes an ordinary user and removes the profile, the role rows and the passkeys', function () {
    $admin = deletionAdmin();
    $target = deletionTarget();

    $editor = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $editor->users()->attach($target->getKey());

    DB::table('passkeys')->insert([
        'user_id' => $target->getKey(),
        'name' => 'Deletion Test Key',
        'credential_id' => 'cred-del-'.uniqid(),
        'credential' => json_encode(['dummy' => 'value']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeTrue()
        ->and(DB::table('identity_user_profiles')->where('user_id', $target->getKey())->exists())->toBeTrue()
        ->and(DB::table('identity_role_user')->where('user_id', $target->getKey())->exists())->toBeTrue()
        ->and(DB::table('passkeys')->where('user_id', $target->getKey())->exists())->toBeTrue();

    app(DeleteUserAction::class)($admin, $target);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeFalse()
        ->and(DB::table('identity_user_profiles')->where('user_id', $target->getKey())->exists())->toBeFalse()
        ->and(DB::table('identity_role_user')->where('user_id', $target->getKey())->exists())->toBeFalse()
        ->and(DB::table('passkeys')->where('user_id', $target->getKey())->exists())->toBeFalse();
});

it('refuses to delete when the actor is not the global administrator', function () {
    Event::fake([UserDeleted::class]);
    Notification::fake();

    $nonAdmin = deletionTarget();
    $target = deletionTarget();

    expect(fn () => app(DeleteUserAction::class)($nonAdmin, $target))
        ->toThrow(AuthorizationException::class);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeTrue();

    Event::assertNotDispatched(UserDeleted::class);
    Notification::assertNothingSent();
});

it('refuses to delete an administrator', function () {
    $admin = deletionAdmin();
    $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();

    /** @var HostUser $secondAdmin */
    $secondAdmin = HostUser::factory()->create();
    $adminRole->users()->attach($secondAdmin->getKey());
    UserProfile::query()->create([
        'user_id' => $secondAdmin->getKey(),
        'username' => 'second_admin_'.$secondAdmin->getKey(),
    ]);

    expect(fn () => app(DeleteUserAction::class)($admin, $secondAdmin))
        ->toThrow(AuthorizationException::class);

    expect(DB::table('users')->where('id', $secondAdmin->getKey())->exists())->toBeTrue();
});

it('refuses to delete oneself', function () {
    $admin = deletionAdmin();
    UserProfile::query()->create([
        'user_id' => $admin->getKey(),
        'username' => 'self_admin_'.$admin->getKey(),
    ]);

    expect(fn () => app(DeleteUserAction::class)($admin, $admin))
        ->toThrow(AuthorizationException::class);

    expect(DB::table('users')->where('id', $admin->getKey())->exists())->toBeTrue();
});

it('refuses to delete the only holder of the owner role even when authorization lets the deletion through', function () {
    Gate::before(fn () => true);
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $admin = deletionTarget();
    $target = deletionTarget();
    $role->users()->attach($target->getKey());

    expect(fn () => app(DeleteUserAction::class)($admin, $target))
        ->toThrow(LastOwnerException::class);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeTrue();
});

it('deletes a holder of the owner role when another user holds it too and authorization lets the deletion through', function () {
    Gate::before(fn () => true);
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $admin = deletionTarget();
    $target = deletionTarget();
    $other = deletionTarget();

    $role->users()->attach($target->getKey());
    $role->users()->attach($other->getKey());

    app(DeleteUserAction::class)($admin, $target);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeFalse()
        ->and(DB::table('users')->where('id', $other->getKey())->exists())->toBeTrue()
        ->and($other->refresh()->hasRole('admin'))->toBeTrue();
});

it('dispatches UserDeleted with the ids, the address and the reason after the deletion', function () {
    $admin = deletionAdmin();
    $target = deletionTarget();
    $targetEmail = (string) $target->getAttribute('email');

    Event::fake([UserDeleted::class]);

    app(DeleteUserAction::class)($admin, $target, 'Account terminated');

    Event::assertDispatched(UserDeleted::class, function (UserDeleted $event) use ($target, $admin, $targetEmail) {
        return $event->userId === $target->getKey()
            && $event->actorId === $admin->getAuthIdentifier()
            && $event->userEmail === $targetEmail
            && $event->reason === 'Account terminated';
    });
});

it('queues the deletion mail to the address read before the deletion', function () {
    $admin = deletionAdmin();
    $target = deletionTarget();
    $targetEmail = (string) $target->getAttribute('email');

    Notification::fake();

    app(DeleteUserAction::class)($admin, $target, 'Account terminated');

    Notification::assertSentOnDemand(
        UserDeletedNotification::class,
        function ($notification, array $channels, mixed $notifiable) use ($targetEmail) {
            return in_array('mail', $channels, true)
                && $notification instanceof ShouldQueue
                && $notification instanceof UserDeletedNotification
                && $notification->reason === 'Account terminated'
                && $notifiable instanceof AnonymousNotifiable
                && $notifiable->routes['mail'] === $targetEmail;
        }
    );
});

it('refuses a reason longer than 500 characters and deletes nothing', function () {
    $admin = deletionAdmin();
    $target = deletionTarget();

    Event::fake([UserDeleted::class]);
    Notification::fake();

    $caught = null;

    try {
        app(DeleteUserAction::class)($admin, $target, str_repeat('a', 501));
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('reason');

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeTrue();

    Event::assertNotDispatched(UserDeleted::class);
    Notification::assertNothingSent();
});

it('ends the sessions of a deleted user', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $admin = deletionAdmin();
        $target = deletionTarget();
        $other = deletionTarget();

        DB::table('sessions')->insert([
            [
                'id' => 'del_session_target',
                'user_id' => $target->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'UserDeletionTest',
                'payload' => 'payload',
                'last_activity' => time(),
            ],
            [
                'id' => 'del_session_other',
                'user_id' => $other->getKey(),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'UserDeletionTest',
                'payload' => 'payload',
                'last_activity' => time(),
            ],
        ]);

        app(DeleteUserAction::class)($admin, $target);

        expect(DB::table('sessions')->where('user_id', $target->getKey())->exists())->toBeFalse()
            ->and(DB::table('sessions')->where('user_id', $other->getKey())->exists())->toBeTrue();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});
