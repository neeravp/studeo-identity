<?php

declare(strict_types=1);

use Carbon\Carbon;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    Carbon::setTestNow('2026-11-01 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('reports a username used by the profile of another user as taken', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    UserProfile::query()->create([
        'user_id' => $userA->getKey(),
        'username' => 'alice_taken',
    ]);

    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();

    expect(UserProfile::isUsernameTaken('alice_taken', $userB))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('alice_taken'))->toBeTrue();
});

it('does not report the current username of the same user as taken', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    UserProfile::query()->create([
        'user_id' => $userA->getKey(),
        'username' => 'alice_current',
    ]);

    expect(UserProfile::isUsernameTaken('alice_current', $userA))->toBeFalse();
});

it('reports an active reservation of another user as taken', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();

    UsernameReservation::query()->create([
        'username' => 'reserved_other',
        'reserved_by_user_id' => (string) $userA->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    UsernameReservation::query()->create([
        'username' => 'reserved_null_owner',
        'reserved_by_user_id' => null,
        'reserved_until' => now()->addDays(7),
    ]);

    expect(UserProfile::isUsernameTaken('reserved_other', $userB))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('reserved_other'))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('reserved_null_owner', $userB))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('reserved_null_owner'))->toBeTrue();
});

it('does not report an expired reservation as taken', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();

    UsernameReservation::query()->create([
        'username' => 'expired_name',
        'reserved_by_user_id' => (string) $userA->getKey(),
        'reserved_until' => now()->subDays(1),
    ]);

    UsernameReservation::query()->create([
        'username' => 'expired_null',
        'reserved_by_user_id' => null,
        'reserved_until' => now()->subDays(1),
    ]);

    expect(UserProfile::isUsernameTaken('expired_name', $userB))->toBeFalse()
        ->and(UserProfile::isUsernameTaken('expired_name'))->toBeFalse()
        ->and(UserProfile::isUsernameTaken('expired_null', $userB))->toBeFalse()
        ->and(UserProfile::isUsernameTaken('expired_null'))->toBeFalse();
});

it('does not report an active reservation of the same user as taken', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();

    UsernameReservation::query()->create([
        'username' => 'reserved_same',
        'reserved_by_user_id' => (string) $userA->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    expect(UserProfile::isUsernameTaken('reserved_same', $userA))->toBeFalse();
});

it('reports a free username as not taken and compares in lower case', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    UserProfile::query()->create([
        'user_id' => $userA->getKey(),
        'username' => 'alice_1',
    ]);

    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();

    expect(UserProfile::isUsernameTaken('free_user'))->toBeFalse()
        ->and(UserProfile::isUsernameTaken('Alice_1', $userA))->toBeFalse()
        ->and(UserProfile::isUsernameTaken('Alice_1', $userB))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('Alice_1'))->toBeTrue();
});

it('compares the username of a reservation in lower case', function () {
    /** @var HostUser $userA */
    $userA = HostUser::factory()->create();
    /** @var HostUser $userB */
    $userB = HostUser::factory()->create();

    UsernameReservation::query()->create([
        'username' => 'reserved_x',
        'reserved_by_user_id' => (string) $userA->getKey(),
        'reserved_until' => now()->addDays(7),
    ]);

    expect(UserProfile::isUsernameTaken('Reserved_X', $userB))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('Reserved_X'))->toBeTrue()
        ->and(UserProfile::isUsernameTaken('Reserved_X', $userA))->toBeFalse();
});
