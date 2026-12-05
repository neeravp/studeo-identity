<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Actions\DeleteUserAction;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function deletedUsernameAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function deletedUsernameTarget(bool $withProfile = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'del_res_'.$user->getKey(),
        ]);
    }

    return $user;
}

it('reserves the username of the deleted user for the configured number of days', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    config()->set('identity.username.reservation_days', 45);

    $admin = deletedUsernameAdmin();
    $target = deletedUsernameTarget();
    $username = (string) $target->profile?->username;

    app(DeleteUserAction::class)($admin, $target);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeFalse();

    $row = DB::table(Tables::name('username_reservations'))->where('username', $username)->first();

    expect($row)->not->toBeNull();
    assert($row !== null);
    expect($row->reserved_by_user_id)->toBe((string) $target->getKey())
        ->and(Carbon::parse((string) $row->reserved_until)->equalTo(now()->addDays(45)))->toBeTrue();
});

it('reserves nothing and still deletes a user who has no profile row', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');

    $admin = deletedUsernameAdmin();
    $target = deletedUsernameTarget(false);

    expect($target->profile)->toBeNull();

    app(DeleteUserAction::class)($admin, $target);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeFalse()
        ->and(DB::table(Tables::name('username_reservations'))->count())->toBe(0);
});

it('replaces a stale reservation of the same username', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    config()->set('identity.username.reservation_days', 30);

    $admin = deletedUsernameAdmin();
    $target = deletedUsernameTarget();
    $username = (string) $target->profile?->username;

    DB::table(Tables::name('username_reservations'))->insert([
        'username' => $username,
        'reserved_by_user_id' => 'stale_user_999',
        'reserved_until' => now()->subDays(10),
        'created_at' => now()->subDays(40),
        'updated_at' => now()->subDays(40),
    ]);

    expect(DB::table(Tables::name('username_reservations'))->where('username', $username)->count())->toBe(1);

    app(DeleteUserAction::class)($admin, $target);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeFalse();

    $rows = DB::table(Tables::name('username_reservations'))->where('username', $username)->get();

    expect($rows)->toHaveCount(1);
    $row = $rows->first();
    assert($row !== null);
    expect($row->reserved_by_user_id)->toBe((string) $target->getKey())
        ->and(Carbon::parse((string) $row->reserved_until)->equalTo(now()->addDays(30)))->toBeTrue();
});

it('leaves no reservation when the deletion is refused', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
    Gate::before(fn () => true);
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $admin = deletedUsernameTarget();
    $target = deletedUsernameTarget();
    $role->users()->attach($target->getKey());
    $username = (string) $target->profile?->username;

    expect(fn () => app(DeleteUserAction::class)($admin, $target))
        ->toThrow(LastOwnerException::class);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeTrue()
        ->and(DB::table(Tables::name('username_reservations'))->where('username', $username)->exists())->toBeFalse();
});

it('keeps the reservation after the user is gone', function () {
    Carbon::setTestNow('2026-11-01 12:00:00');

    $admin = deletedUsernameAdmin();
    $target = deletedUsernameTarget();
    $username = (string) $target->profile?->username;

    app(DeleteUserAction::class)($admin, $target);

    expect(DB::table('users')->where('id', $target->getKey())->exists())->toBeFalse();

    $isReserved = DB::table(Tables::name('username_reservations'))
        ->where('username', $username)
        ->where('reserved_until', '>', now())
        ->exists();

    expect($isReserved)->toBeTrue();
});
