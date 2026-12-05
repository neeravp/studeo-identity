<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\UpdateUsernameAction;
use Studeo\Identity\Events\UsernameChanged;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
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

function updateUsernameUser(string $username = 'current_user'): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => $username,
    ]);

    return $user;
}

it('changes the username, stamps the time and dispatches UsernameChanged with the old and the new name', function () {
    Event::fake([UsernameChanged::class]);

    $user = updateUsernameUser('old_name');

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'new_name');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('new_name')
        ->and($profile->username_changed_at?->equalTo(now()))->toBeTrue();

    Event::assertDispatched(UsernameChanged::class, function (UsernameChanged $event) use ($user) {
        return $event->user->getKey() === $user->getKey()
            && $event->oldUsername === 'old_name'
            && $event->newUsername === 'new_name';
    });
});

it('creates the missing profile row of a user who has none and then changes its generated username', function () {
    Event::fake([UsernameChanged::class]);

    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'chosen_name');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('chosen_name')
        ->and($profile->username_changed_at?->equalTo(now()))->toBeTrue();

    Event::assertDispatched(UsernameChanged::class, function (UsernameChanged $event) use ($user) {
        return $event->user->getKey() === $user->getKey()
            && $event->newUsername === 'chosen_name'
            && $event->oldUsername !== 'chosen_name';
    });
});

it('trims and lower-cases the new username', function () {
    $user = updateUsernameUser('old_name');

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, '  New_Name  ');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('new_name');
});

it('refuses a username that is not well-formed or is a reserved word and changes nothing', function (string $invalidUsername) {
    $user = updateUsernameUser('valid_old');

    $action = app(UpdateUsernameAction::class);
    $caught = null;

    try {
        $action($user, $user, $invalidUsername);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();
    assert($caught instanceof ValidationException);
    expect($caught->errors())->toHaveKey('username')
        ->and($caught->errors()['username'])->toContain('The username is not valid.');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('valid_old');
})->with([
    'an at sign' => 'user@name',
    'too short' => 'tiny',
    'too long' => 'this_username_is_way_too_long',
    'the reserved word admin' => 'admin',
]);

it('refuses a username used by the profile of another user with the taken message and changes nothing', function () {
    $other = updateUsernameUser('other_user');
    $user = updateUsernameUser('my_user');

    $action = app(UpdateUsernameAction::class);
    $caught = null;

    try {
        $action($user, $user, 'other_user');
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();
    assert($caught instanceof ValidationException);
    expect($caught->errors())->toHaveKey('username')
        ->and($caught->errors()['username'])->toContain('The username has already been taken.');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('my_user');
});

it('refuses a username held by an active reservation of another user and accepts one whose reservation has expired', function () {
    $other = updateUsernameUser('other_user');

    UsernameReservation::query()->create([
        'username' => 'reserved_name',
        'reserved_by_user_id' => (string) $other->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    UsernameReservation::query()->create([
        'username' => 'expired_name',
        'reserved_by_user_id' => (string) $other->getKey(),
        'reserved_until' => now()->subDay(),
    ]);

    $user = updateUsernameUser('my_user');

    $action = app(UpdateUsernameAction::class);
    $caught = null;

    try {
        $action($user, $user, 'reserved_name');
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();
    assert($caught instanceof ValidationException);
    expect($caught->errors())->toHaveKey('username')
        ->and($caught->errors()['username'])->toContain('The username has already been taken.');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('my_user');

    $action($user, $user, 'expired_name');

    $profile->refresh();
    expect($profile->username)->toBe('expired_name');
});

it('refuses a change inside the cooldown and accepts it after the configured days', function () {
    $user = updateUsernameUser('initial_name');

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'second_name');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('second_name');

    Carbon::setTestNow(now()->addDay());

    $caught = null;
    try {
        $action($user, $user, 'third_name');
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();
    assert($caught instanceof ValidationException);
    expect($caught->errors())->toHaveKey('username')
        ->and($caught->errors()['username'])->toContain('You can change your username again later.');

    $profile->refresh();
    expect($profile->username)->toBe('second_name');

    Carbon::setTestNow(now()->addDays(5));

    $action($user, $user, 'third_name');

    $profile->refresh();
    expect($profile->username)->toBe('third_name');
});

it('reserves the surrendered username for the configured days', function () {
    $user = updateUsernameUser('surrendered_name');

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'new_shiny_name');

    $reservation = UsernameReservation::query()->where('username', 'surrendered_name')->first();
    expect($reservation)->not->toBeNull();
    assert($reservation !== null);
    expect($reservation->reserved_by_user_id)->toBe((string) $user->getKey())
        ->and($reservation->reserved_until->equalTo(now()->addDays(7)))->toBeTrue();
});

it('replaces a stale reservation of the surrendered username', function () {
    $user = updateUsernameUser('surrendered_old');

    UsernameReservation::query()->create([
        'username' => 'surrendered_old',
        'reserved_by_user_id' => 'stale_owner_123',
        'reserved_until' => now()->subDays(10),
    ]);

    expect(UsernameReservation::query()->where('username', 'surrendered_old')->count())->toBe(1);

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'brand_new_name');

    $reservations = UsernameReservation::query()->where('username', 'surrendered_old')->get();
    expect($reservations)->toHaveCount(1);
    $row = $reservations->first();
    assert($row !== null);
    expect($row->reserved_by_user_id)->toBe((string) $user->getKey())
        ->and($row->reserved_until->equalTo(now()->addDays(7)))->toBeTrue();
});

it('does nothing and dispatches no event when the new username equals the current one', function () {
    Event::fake([UsernameChanged::class]);

    $user = updateUsernameUser('same_name');
    $originalChangedAt = now()->subDays(10);
    UserProfile::query()->forUser($user)->update(['username_changed_at' => $originalChangedAt]);

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'SAME_NAME');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('same_name')
        ->and($profile->username_changed_at?->equalTo($originalChangedAt))->toBeTrue();

    expect(UsernameReservation::query()->where('username', 'same_name')->exists())->toBeFalse();
    Event::assertNotDispatched(UsernameChanged::class);
});

it('refuses an actor who is not the user', function () {
    $actor = updateUsernameUser('actor_user');
    $target = updateUsernameUser('target_user');

    $action = app(UpdateUsernameAction::class);
    $caught = null;

    try {
        $action($actor, $target, 'new_name');
    } catch (AuthorizationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AuthorizationException::class);

    $profile = UserProfile::query()->forUser($target)->firstOrFail();
    expect($profile->username)->toBe('target_user');
});

it('lets a user reclaim a username that their own active reservation holds and deletes that reservation', function () {
    $user = updateUsernameUser('other_username');

    UsernameReservation::query()->create([
        'username' => 'wanted_name',
        'reserved_by_user_id' => (string) $user->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'wanted_name');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('wanted_name');

    expect(UsernameReservation::query()->where('username', 'wanted_name')->exists())->toBeFalse();

    $surrendered = UsernameReservation::query()->where('username', 'other_username')->first();
    expect($surrendered)->not->toBeNull();
    assert($surrendered !== null);
    expect($surrendered->reserved_by_user_id)->toBe((string) $user->getKey())
        ->and($surrendered->reserved_until->equalTo(now()->addDays(7)))->toBeTrue();
});

it('deletes the user\'s own expired reservation of the new username too', function () {
    $user = updateUsernameUser('other_username');

    UsernameReservation::query()->create([
        'username' => 'wanted_name',
        'reserved_by_user_id' => (string) $user->getKey(),
        'reserved_until' => now()->subDay(),
    ]);

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'wanted_name');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('wanted_name');

    expect(UsernameReservation::query()->where('username', 'wanted_name')->exists())->toBeFalse();
});

it('keeps a reservation of another user for the new username', function () {
    $other = updateUsernameUser('other_user');
    $user = updateUsernameUser('my_user');

    $expiredAt = now()->subDays(2);
    UsernameReservation::query()->create([
        'username' => 'wanted_name',
        'reserved_by_user_id' => (string) $other->getKey(),
        'reserved_until' => $expiredAt,
    ]);

    $action = app(UpdateUsernameAction::class);
    $action($user, $user, 'wanted_name');

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('wanted_name');

    $otherReservation = UsernameReservation::query()->where('username', 'wanted_name')->first();
    expect($otherReservation)->not->toBeNull();
    assert($otherReservation !== null);
    expect($otherReservation->reserved_by_user_id)->toBe((string) $other->getKey())
        ->and($otherReservation->reserved_until->equalTo($expiredAt))->toBeTrue();
});

it('refuses a reclaim inside the cooldown and keeps the reservation', function () {
    $user = updateUsernameUser('current_name');
    UserProfile::query()->forUser($user)->update([
        'username_changed_at' => now()->subDay(),
    ]);

    $reservedUntil = now()->addDays(7);
    UsernameReservation::query()->create([
        'username' => 'reclaimed_name',
        'reserved_by_user_id' => (string) $user->getKey(),
        'reserved_until' => $reservedUntil,
    ]);

    $action = app(UpdateUsernameAction::class);
    $caught = null;

    try {
        $action($user, $user, 'reclaimed_name');
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();
    assert($caught instanceof ValidationException);
    expect($caught->errors())->toHaveKey('username')
        ->and($caught->errors()['username'])->toContain('You can change your username again later.');

    $reservation = UsernameReservation::query()->where('username', 'reclaimed_name')->first();
    expect($reservation)->not->toBeNull();
    assert($reservation !== null);
    expect($reservation->reserved_by_user_id)->toBe((string) $user->getKey())
        ->and($reservation->reserved_until->equalTo($reservedUntil))->toBeTrue();

    $profile = UserProfile::query()->forUser($user)->firstOrFail();
    expect($profile->username)->toBe('current_name');
});
