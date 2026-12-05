<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\LogoutOtherSessionsAction;
use Studeo\Identity\Events\OtherDevicesLoggedOut;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

function logoutOtherSessionsCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function logoutOtherSessionsInsertSession(
    string $sessionId,
    HostUser $user,
    ?string $ipAddress = '127.0.0.1',
    ?string $userAgent = 'LogoutOtherSessionsActionTest',
    ?int $lastActivity = null,
): void {
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => $ipAddress,
        'user_agent' => $userAgent,
        'payload' => 'payload-data',
        'last_activity' => $lastActivity ?? time(),
    ]);
}

it('deletes the other sessions of the user and keeps the current one', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsCreateUser();

        logoutOtherSessionsInsertSession('current_id', $user);
        logoutOtherSessionsInsertSession('session_user_2', $user);
        logoutOtherSessionsInsertSession('session_user_3', $user);

        $action = app(LogoutOtherSessionsAction::class);
        $action($user, $user, 'current_id');

        $remaining = DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all();
        expect($remaining)->toBe(['current_id']);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('keeps the sessions of other users', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsCreateUser();
        $other = logoutOtherSessionsCreateUser();

        logoutOtherSessionsInsertSession('current_id', $user);
        logoutOtherSessionsInsertSession('session_user_2', $user);
        logoutOtherSessionsInsertSession('session_other', $other);

        $action = app(LogoutOtherSessionsAction::class);
        $action($user, $user, 'current_id');

        expect(DB::table('sessions')->where('id', 'session_other')->exists())->toBeTrue()
            ->and(DB::table('sessions')->where('user_id', $other->getKey())->count())->toBe(1);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('clears the remember token of the user', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsCreateUser();
        $user->setRememberToken('test-remember-token-val');
        $user->save();

        expect(DB::table('users')->where('id', $user->getKey())->value('remember_token'))->toBe('test-remember-token-val');

        $action = app(LogoutOtherSessionsAction::class);
        $action($user, $user, 'current_id');

        expect(DB::table('users')->where('id', $user->getKey())->value('remember_token'))->toBeNull();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('dispatches the event with the id of the user', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        Event::fake([OtherDevicesLoggedOut::class]);

        $user = logoutOtherSessionsCreateUser();

        $action = app(LogoutOtherSessionsAction::class);
        $action($user, $user, 'current_id');

        Event::assertDispatched(OtherDevicesLoggedOut::class, function (OtherDevicesLoggedOut $event) use ($user): bool {
            return $event->userId === $user->getKey();
        });
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('deletes every session of the user when no current session is given', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = logoutOtherSessionsCreateUser();

        logoutOtherSessionsInsertSession('session_1', $user);
        logoutOtherSessionsInsertSession('session_2', $user);

        $action = app(LogoutOtherSessionsAction::class);
        $action($user, $user);

        expect(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('refuses with the named exception on a driver other than database and changes nothing', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'array');

    try {
        Event::fake([OtherDevicesLoggedOut::class]);

        $user = logoutOtherSessionsCreateUser();
        $user->setRememberToken('test-remember-token-val');
        $user->save();

        logoutOtherSessionsInsertSession('session_1', $user);

        $action = app(LogoutOtherSessionsAction::class);

        expect(fn () => $action($user, $user, 'current_id'))
            ->toThrow(UnsupportedSessionDriverException::class);

        expect(DB::table('sessions')->where('id', 'session_1')->exists())->toBeTrue()
            ->and(DB::table('users')->where('id', $user->getKey())->value('remember_token'))->toBe('test-remember-token-val');

        Event::assertNotDispatched(OtherDevicesLoggedOut::class);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('refuses to log out the devices of another user and changes nothing', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        Event::fake([OtherDevicesLoggedOut::class]);

        $actor = logoutOtherSessionsCreateUser();
        $target = logoutOtherSessionsCreateUser();
        $target->setRememberToken('test-remember-token-val');
        $target->save();

        logoutOtherSessionsInsertSession('session_target_1', $target);

        $action = app(LogoutOtherSessionsAction::class);

        expect(fn () => $action($actor, $target, 'session_target_1'))
            ->toThrow(AuthorizationException::class);

        expect(DB::table('sessions')->where('id', 'session_target_1')->exists())->toBeTrue()
            ->and(DB::table('users')->where('id', $target->getKey())->value('remember_token'))->toBe('test-remember-token-val');

        Event::assertNotDispatched(OtherDevicesLoggedOut::class);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});
