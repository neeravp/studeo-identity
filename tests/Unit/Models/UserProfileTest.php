<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('derives table name from configuration via Tables helper', function () {
    $profile = new UserProfile;

    expect($profile->getTable())->toBe(Tables::name('user_profiles'));

    config()->set('identity.table_prefix', 'test_');
    config()->set('identity.tables.user_profiles', 'custom_profiles');

    expect($profile->getTable())->toBe('test_custom_profiles');
});

it('belongs to host user model via belongsTo relationship', function () {
    $user = HostUser::factory()->create();
    $profile = UserProfile::factory()->create([
        'user_id' => $user->getKey(),
        'username' => 'alice',
    ]);

    $relationship = $profile->user();

    expect($relationship)->toBeInstanceOf(BelongsTo::class)
        ->and($profile->user)->not->toBeNull()
        ->and($profile->user?->getKey())->toBe($user->getKey());
});

it('casts timestamp columns to Carbon datetime instances', function () {
    $user = HostUser::factory()->create();
    $now = now();

    $profile = UserProfile::create([
        'user_id' => $user->getKey(),
        'username' => 'charlie',
        'username_changed_at' => $now,
        'invited_at' => $now,
        'invitation_accepted_at' => $now,
    ]);

    $reloaded = UserProfile::query()->find($profile->getKey());
    expect($reloaded)->not->toBeNull();
    assert($reloaded instanceof UserProfile);

    expect($reloaded->username_changed_at)->toBeInstanceOf(Carbon::class)
        ->and($reloaded->invited_at)->toBeInstanceOf(Carbon::class)
        ->and($reloaded->invitation_accepted_at)->toBeInstanceOf(Carbon::class);
});

it('saves valid user profile records from factory output', function () {
    $profile = UserProfile::factory()->create([
        'username' => 'sarah',
        'bio' => 'Developer and educator',
        'avatar' => 'https://example.com/avatar.jpg',
        'phone' => '+15551234567',
        'timezone' => 'UTC',
    ]);

    expect($profile->exists)->toBeTrue()
        ->and($profile->username)->toBe('sarah')
        ->and($profile->bio)->toBe('Developer and educator')
        ->and($profile->avatar)->toBe('https://example.com/avatar.jpg')
        ->and($profile->phone)->toBe('+15551234567')
        ->and($profile->timezone)->toBe('UTC');
});

it('casts suspended_at to a date', function () {
    $user = HostUser::factory()->create();

    $profile = UserProfile::create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_date_test',
        'suspended_at' => '2026-10-30 12:00:00',
    ]);

    $reloaded = UserProfile::query()->find($profile->getKey());
    expect($reloaded)->not->toBeNull();
    assert($reloaded instanceof UserProfile);

    expect($reloaded->suspended_at)->toBeInstanceOf(Carbon::class)
        ->and($reloaded->suspended_at?->format('Y-m-d H:i:s'))->toBe('2026-10-30 12:00:00');
});

it('says a profile is suspended only when suspended_at is set', function (?string $timestamp, bool $expected) {
    $user = HostUser::factory()->create();

    $profile = UserProfile::create([
        'user_id' => $user->getKey(),
        'username' => 'status_test_'.uniqid(),
        'suspended_at' => $timestamp,
    ]);

    expect($profile->isSuspended())->toBe($expected);
})->with([
    'suspended' => [now()->toISOString(), true],
    'not suspended' => [null, false],
]);

it('keeps only suspended profiles with the suspended scope', function () {
    $userA = HostUser::factory()->create();
    $userB = HostUser::factory()->create();

    $profileA = UserProfile::create([
        'user_id' => $userA->getKey(),
        'username' => 'suspended_scope_a',
        'suspended_at' => '2026-10-31 12:00:00',
    ]);

    $profileB = UserProfile::create([
        'user_id' => $userB->getKey(),
        'username' => 'suspended_scope_b',
        'suspended_at' => null,
    ]);

    $results = UserProfile::query()->suspended()->pluck('id')->all();

    expect($results)->toContain($profileA->getKey())
        ->and($results)->not->toContain($profileB->getKey());
});

it('keeps only the profile of the given user with the forUser scope', function () {
    $userA = HostUser::factory()->create();
    $userB = HostUser::factory()->create();

    $profileA = UserProfile::create([
        'user_id' => $userA->getKey(),
        'username' => 'for_user_scope_a',
    ]);

    $profileB = UserProfile::create([
        'user_id' => $userB->getKey(),
        'username' => 'for_user_scope_b',
    ]);

    $results = UserProfile::query()->forUser($userA)->pluck('id')->all();

    expect($results)->toContain($profileA->getKey())
        ->and($results)->not->toContain($profileB->getKey());
});

it('agrees between the user query and the profile row on who is suspended', function (?string $timestamp) {
    $user = HostUser::factory()->create();

    $profile = UserProfile::create([
        'user_id' => $user->getKey(),
        'username' => 'agreement_'.uniqid(),
        'suspended_at' => $timestamp,
    ]);

    expect(UserProfile::isUserSuspended($user))->toBe($profile->isSuspended());
})->with([
    'suspended now' => [now()->toISOString()],
    'suspended with a date in the future' => [now()->addDay()->toISOString()],
    'not suspended' => [null],
]);
