<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Studeo\Identity\Actions\RegisterUserAction;
use Studeo\Identity\Data\RegisterUserInput;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\TestDatabase;

// The validator draws one random string the first time a test builds one; build it first so the sequence belongs to the generator.
/**
 * @param  list<string>  $sequence
 */
function fixRandomStrings(array $sequence): void
{
    Validator::make([], []);
    Str::createRandomStringsUsingSequence($sequence);
}

it('generates a random username containing lowercase letters digits hyphens and underscores upon registration without colliding', function () {
    $action = app(RegisterUserAction::class);

    /** @var HostUser $user1 */
    $user1 = $action(RegisterUserInput::fromValidated([
        'name' => 'User One',
        'email' => 'user1@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    /** @var HostUser $user2 */
    $user2 = $action(RegisterUserInput::fromValidated([
        'name' => 'User Two',
        'email' => 'user2@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    $pattern = (string) config('identity.username.pattern', '/^[a-z0-9_-]+$/');
    $minLength = (int) config('identity.username.min_length', 8);

    expect($user1->profile?->username)->toMatch($pattern)
        ->and(strlen((string) $user1->profile?->username))->toBeGreaterThanOrEqual($minLength)
        ->and($user1->profile?->username)->not->toBe('user1@example.com')
        ->and($user1->profile?->username)->not->toBe('User One')
        ->and($user2->profile?->username)->toMatch($pattern)
        ->and($user1->profile?->username)->not->toBe($user2->profile?->username);
});

it('retries username generation when a randomly generated username collides with an existing username', function () {
    $action = app(RegisterUserAction::class);

    $existingUser = HostUser::factory()->create();
    UserProfile::create([
        'user_id' => $existingUser->getKey(),
        'username' => 'existingname',
    ]);

    fixRandomStrings(['existingname', 'uniquename']);

    try {
        /** @var HostUser $newUser */
        $newUser = $action(RegisterUserInput::fromValidated([
            'name' => 'New User',
            'email' => 'newuser@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));

        expect($newUser->profile?->username)->toBe('uniquename');
    } finally {
        Str::createRandomStringsNormally();
    }
});

it('stores usernames in lower case and enforces uniqueness on the stored value', function () {
    $action = app(RegisterUserAction::class);

    fixRandomStrings(['MixedCase1', 'MIXEDCASE1', 'secondunique']);

    try {
        /** @var HostUser $user1 */
        $user1 = $action(RegisterUserInput::fromValidated([
            'name' => 'User One',
            'email' => 'userone@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));

        expect($user1->profile?->username)->toBe('mixedcase1');

        /** @var HostUser $user2 */
        $user2 = $action(RegisterUserInput::fromValidated([
            'name' => 'User Two',
            'email' => 'usertwo@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));

        expect($user2->profile?->username)->toBe('secondunique');
    } finally {
        Str::createRandomStringsNormally();
    }
});

it('prevents concurrent claiming of the same username because the database unique index lets exactly one claim succeed', function () {
    $driver = TestDatabase::driver();
    config()->set('database.connections.second', config("database.connections.{$driver}"));

    $userA = HostUser::factory()->create();
    $userB = HostUser::factory()->create();

    $claimedUsername = 'concurrentclaim';

    try {
        DB::connection($driver)->table(Tables::name('user_profiles'))->insert([
            'user_id' => $userA->getKey(),
            'username' => $claimedUsername,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection($driver)->commit();

        $exception = null;
        try {
            DB::connection('second')->table(Tables::name('user_profiles'))->insert([
                'user_id' => $userB->getKey(),
                'username' => $claimedUsername,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            $exception = $e;
        }

        expect($exception)->not->toBeNull()
            ->and(DB::connection($driver)->table(Tables::name('user_profiles'))->where('username', $claimedUsername)->count())->toBe(1);
    } finally {
        DB::connection($driver)->table(Tables::name('user_profiles'))->where('username', $claimedUsername)->delete();
        DB::connection($driver)->table('users')->whereIn('id', [$userA->getKey(), $userB->getKey()])->delete();
        DB::connection($driver)->commit();
        DB::purge('second');
    }
});

it('draws again when the generated username is reserved by configuration or by an active reservation', function () {
    $action = app(RegisterUserAction::class);

    fixRandomStrings(['admin', 'validfromconfig']);

    try {
        /** @var HostUser $user1 */
        $user1 = $action(RegisterUserInput::fromValidated([
            'name' => 'User Config',
            'email' => 'userconfig@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));

        expect($user1->profile?->username)->toBe('validfromconfig');
    } finally {
        Str::createRandomStringsNormally();
    }

    DB::table(Tables::name('username_reservations'))->insert([
        'username' => 'activeheld',
        'reserved_until' => now()->addHours(2),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    fixRandomStrings(['activeheld', 'validfromreservation']);

    try {
        /** @var HostUser $user2 */
        $user2 = $action(RegisterUserInput::fromValidated([
            'name' => 'User Reserved',
            'email' => 'userreserved@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));

        expect($user2->profile?->username)->toBe('validfromreservation');
    } finally {
        Str::createRandomStringsNormally();
    }
});
