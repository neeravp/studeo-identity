<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Studeo\Identity\Support\UserSessions;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function userSessionsCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function userSessionsInsertSession(string $sessionId, HostUser $user): void
{
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'UserSessionsTest',
        'payload' => 'payload-data',
        'last_activity' => time(),
    ]);
}

it('deletes the session rows of the user and keeps the rows of others', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $target = userSessionsCreateUser();
        $other = userSessionsCreateUser();

        userSessionsInsertSession('session_target_1', $target);
        userSessionsInsertSession('session_target_2', $target);
        userSessionsInsertSession('session_other_1', $other);

        expect(DB::table('sessions')->where('user_id', $target->getKey())->count())->toBe(2)
            ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);

        app(UserSessions::class)->endSessions($target);

        expect(DB::table('sessions')->where('user_id', $target->getKey())->count())->toBe(0)
            ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('does nothing on a driver other than database', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'array');

    try {
        $user = userSessionsCreateUser();

        DB::enableQueryLog();

        app(UserSessions::class)->endSessions($user);

        expect(DB::getQueryLog())->toBeEmpty();
    } finally {
        DB::disableQueryLog();
        config()->set('session.driver', $originalDriver);
    }
});

it('clears the remember-me token of the user', function () {
    $user = userSessionsCreateUser();
    $user->setRememberToken('test-remember-token-12345');
    $user->save();

    $stored = DB::table('users')->where('id', $user->getKey())->value('remember_token');
    expect($stored)->toBe('test-remember-token-12345');

    app(UserSessions::class)->clearRememberToken($user);

    $reloaded = DB::table('users')->where('id', $user->getKey())->value('remember_token');
    expect($reloaded)->toBeNull();
});
