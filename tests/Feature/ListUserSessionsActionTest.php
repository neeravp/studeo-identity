<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Studeo\Identity\Actions\ListUserSessionsAction;
use Studeo\Identity\Data\SessionData;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

function listUserSessionsCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function listUserSessionsInsertSession(
    string $sessionId,
    HostUser $user,
    ?string $ipAddress = '127.0.0.1',
    ?string $userAgent = 'ListUserSessionsActionTest',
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

it('lists the sessions of the user newest first with a hashed id', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        $other = listUserSessionsCreateUser();

        $now = time();
        listUserSessionsInsertSession('session_a', $user, '192.168.1.1', 'Agent A', $now - 200);
        listUserSessionsInsertSession('session_c', $user, '192.168.1.3', 'Agent C', $now);
        listUserSessionsInsertSession('session_b', $user, '192.168.1.2', 'Agent B', $now - 100);
        listUserSessionsInsertSession('session_other', $other, '10.0.0.1', 'Agent Other', $now + 100);

        $action = app(ListUserSessionsAction::class);
        $sessions = $action($user, $user);

        expect($sessions)->toHaveCount(3)
            ->and($sessions[0]->id)->toBe(hash('sha256', 'session_c'))
            ->and($sessions[1]->id)->toBe(hash('sha256', 'session_b'))
            ->and($sessions[2]->id)->toBe(hash('sha256', 'session_a'))
            ->and($sessions[0]->ipAddress)->toBe('192.168.1.3')
            ->and($sessions[0]->userAgent)->toBe('Agent C')
            ->and($sessions[0]->lastActivity)->toBe($now);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('names the device of each session in a readable label and keeps the raw user agent', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        $chrome = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
        $now = time();
        listUserSessionsInsertSession('session_label_known', $user, '192.168.1.1', $chrome, $now);
        listUserSessionsInsertSession('session_label_unknown', $user, '192.168.1.2', 'Agent X', $now - 100);
        listUserSessionsInsertSession('session_label_missing', $user, '192.168.1.3', null, $now - 200);

        $sessions = app(ListUserSessionsAction::class)($user, $user);

        expect($sessions[0]->label)->toBe('Chrome on macOS')
            ->and($sessions[0]->userAgent)->toBe($chrome)
            ->and($sessions[1]->label)->toBe('Unknown device')
            ->and($sessions[1]->userAgent)->toBe('Agent X')
            ->and($sessions[2]->label)->toBe('Unknown device')
            ->and($sessions[2]->userAgent)->toBeNull();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('never returns a raw session id', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        listUserSessionsInsertSession('session_raw_alpha', $user);
        listUserSessionsInsertSession('session_raw_beta', $user);

        $action = app(ListUserSessionsAction::class);
        $sessions = $action($user, $user);

        $json = (string) json_encode($sessions);

        expect($json)->not->toContain('session_raw_alpha')
            ->and($json)->not->toContain('session_raw_beta');
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('keeps a null ip address and a null user agent null', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        listUserSessionsInsertSession('session_null_fields', $user, null, null);

        $action = app(ListUserSessionsAction::class);
        $sessions = $action($user, $user);

        expect($sessions)->toHaveCount(1)
            ->and($sessions[0]->ipAddress)->toBeNull()
            ->and($sessions[0]->userAgent)->toBeNull();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('marks only the current device', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        $now = time();
        listUserSessionsInsertSession('session_curr_1', $user, '127.0.0.1', 'Agent', $now);
        listUserSessionsInsertSession('session_curr_2', $user, '127.0.0.1', 'Agent', $now - 10);

        $action = app(ListUserSessionsAction::class);

        $marked = $action($user, $user, 'session_curr_1');
        expect($marked)->toHaveCount(2)
            ->and($marked[0]->isCurrentDevice)->toBeTrue()
            ->and($marked[1]->isCurrentDevice)->toBeFalse();

        $unmarked = $action($user, $user);
        expect($unmarked)->toHaveCount(2)
            ->and($unmarked[0]->isCurrentDevice)->toBeFalse()
            ->and($unmarked[1]->isCurrentDevice)->toBeFalse();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('lists only the sessions of the given user', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        $other = listUserSessionsCreateUser();

        listUserSessionsInsertSession('session_user_only', $user);
        listUserSessionsInsertSession('session_other_only', $other);

        $action = app(ListUserSessionsAction::class);
        $sessions = $action($user, $user);

        expect($sessions)->toHaveCount(1)
            ->and($sessions[0]->id)->toBe(hash('sha256', 'session_user_only'));
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('returns at most one hundred sessions', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = listUserSessionsCreateUser();
        $now = time();

        for ($i = 0; $i <= 100; $i++) {
            listUserSessionsInsertSession(
                sprintf('session_%03d', $i),
                $user,
                '127.0.0.1',
                'Agent',
                $now + $i
            );
        }

        $action = app(ListUserSessionsAction::class);
        $sessions = $action($user, $user);

        $ids = array_map(fn (SessionData $session): string => $session->id, $sessions);

        expect($sessions)->toHaveCount(100)
            ->and($ids)->not->toContain(hash('sha256', 'session_000'));
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('refuses with the named exception on a driver other than database', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'array');

    try {
        $user = listUserSessionsCreateUser();
        listUserSessionsInsertSession('session_test_driver', $user);

        $action = app(ListUserSessionsAction::class);

        expect(fn () => $action($user, $user))
            ->toThrow(UnsupportedSessionDriverException::class);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('refuses to list the sessions of another user', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $actor = listUserSessionsCreateUser();
        $target = listUserSessionsCreateUser();

        $action = app(ListUserSessionsAction::class);

        expect(fn () => $action($actor, $target))
            ->toThrow(AuthorizationException::class);
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});
