<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\DiscardEmailChangeAction;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function discardTestChange(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => $user->email,
        'requested_at' => now(),
    ], $attributes));

    return $change;
}

function discardTestInsertSession(string $sessionId, HostUser $user): void
{
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'DiscardEmailChangeActionTest',
        'payload' => 'payload-data',
        'last_activity' => time(),
    ]);
}

it('deletes the pending change and keeps the applied rows of the user', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $applied = discardTestChange($user, ['applied_at' => now()]);
    $pending = discardTestChange($user);

    expect($applied->id)->toBeLessThan($pending->id);

    $action = app(DiscardEmailChangeAction::class);
    $action($user, $user);

    expect(PendingEmailChange::query()->whereKey($pending->getKey())->exists())->toBeFalse()
        ->and(PendingEmailChange::query()->whereKey($applied->getKey())->exists())->toBeTrue();
});

it('dispatches EmailChangeCancelled with the user key and the new address', function () {
    Event::fake([EmailChangeCancelled::class]);

    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    discardTestChange($user);

    $action = app(DiscardEmailChangeAction::class);
    $action($user, $user);

    Event::assertDispatched(
        EmailChangeCancelled::class,
        fn (EmailChangeCancelled $e): bool => $e->userId === $user->getKey() && $e->newEmail === 'new@example.test',
    );
});

it('ends the other sessions of the user and keeps the session it is given', function () {
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        /** @var HostUser $user */
        $user = HostUser::factory()->create();
        /** @var HostUser $other */
        $other = HostUser::factory()->create();

        discardTestChange($user);
        discardTestInsertSession('current_id', $user);
        discardTestInsertSession('session_user_2', $user);
        discardTestInsertSession('session_other', $other);

        $action = app(DiscardEmailChangeAction::class);
        $action($user, $user, 'current_id');

        $remaining = DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all();
        expect($remaining)->toBe(['current_id'])
            ->and(DB::table('sessions')->where('id', 'session_other')->exists())->toBeTrue();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('leaves the sessions alone and still deletes the change with a session driver other than database', function () {
    $originalDriver = config('session.driver');
    $originalTable = config('session.table');
    config()->set('session.driver', 'array');
    config()->set('session.table', 'identity_missing_sessions_table');

    try {
        /** @var HostUser $user */
        $user = HostUser::factory()->create();
        $change = discardTestChange($user);

        $action = app(DiscardEmailChangeAction::class);
        $action($user, $user, 'current_id');

        expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse();
    } finally {
        config()->set('session.driver', $originalDriver);
        config()->set('session.table', $originalTable);
    }
});

it('clears the remember token of the user', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $user->forceFill(['remember_token' => 'abc'])->save();
    expect($user->refresh()->getRememberToken())->toBe('abc');

    discardTestChange($user);

    $action = app(DiscardEmailChangeAction::class);
    $action($user, $user);

    expect($user->refresh()->getAttribute('remember_token'))->toBeNull();
});

it('refuses with EmailChangeNotPendingException when the user has no pending change, and leaves the pending change of another user untouched', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $otherChange = discardTestChange($other);

    $action = app(DiscardEmailChangeAction::class);

    expect(fn () => $action($user, $user))
        ->toThrow(EmailChangeNotPendingException::class);

    expect(PendingEmailChange::query()->whereKey($otherChange->getKey())->exists())->toBeTrue();
});

it('refuses to discard for another user with AuthorizationException and leaves the row untouched', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $change = discardTestChange($user);

    $action = app(DiscardEmailChangeAction::class);

    expect(fn () => $action($other, $user))
        ->toThrow(AuthorizationException::class);

    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeTrue();
});
