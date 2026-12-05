<?php

declare(strict_types=1);

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Studeo\Identity\Actions\CancelEmailChangeAction;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function cancelTestUser(array $attributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(array_merge([
        'email' => 'old@example.test',
    ], $attributes));

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function cancelTestChange(HostUser $user, array $attributes = []): PendingEmailChange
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

function cancelTestInsertSession(string $sessionId, HostUser $user): void
{
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'CancelEmailChangeActionTest',
        'payload' => 'payload-data',
        'last_activity' => time(),
    ]);
}

it('deletes the pending change and keeps the applied rows of the user', function () {
    /** @var TestCase $this */
    $user = cancelTestUser();
    $applied = cancelTestChange($user, ['applied_at' => now()]);
    $pending = cancelTestChange($user);

    expect($applied->id)->toBeLessThan($pending->id);

    $action = app(CancelEmailChangeAction::class);
    $action($pending->getKey());

    expect(PendingEmailChange::query()->whereKey($pending->getKey())->exists())->toBeFalse()
        ->and(PendingEmailChange::query()->whereKey($applied->getKey())->exists())->toBeTrue();
});

it('refuses an unknown id, and a change that is already applied, with EmailChangeNotPendingException', function () {
    /** @var TestCase $this */
    $user = cancelTestUser();
    $applied = cancelTestChange($user, ['applied_at' => now()]);

    $action = app(CancelEmailChangeAction::class);

    expect(fn () => $action(999999))->toThrow(EmailChangeNotPendingException::class)
        ->and(fn () => $action($applied->getKey()))->toThrow(EmailChangeNotPendingException::class);
});

it('ends every session of the user, also the one it is not given, and keeps the sessions of another user', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = cancelTestUser();
        $other = cancelTestUser(['email' => 'other@example.test']);

        $change = cancelTestChange($user);

        cancelTestInsertSession('session_user_1', $user);
        cancelTestInsertSession('session_user_2', $user);
        cancelTestInsertSession('session_other', $other);

        $action = app(CancelEmailChangeAction::class);
        $action($change->getKey());

        $remaining = DB::table('sessions')->where('user_id', $user->getKey())->pluck('id')->all();
        expect($remaining)->toBe([])
            ->and(DB::table('sessions')->where('id', 'session_other')->exists())->toBeTrue();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('leaves the sessions alone with a session driver other than database and still deletes the change', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    $originalTable = config('session.table');
    config()->set('session.driver', 'array');
    config()->set('session.table', 'identity_missing_sessions_table');

    try {
        $user = cancelTestUser();
        $change = cancelTestChange($user);

        $action = app(CancelEmailChangeAction::class);
        $action($change->getKey());

        expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse();
    } finally {
        config()->set('session.driver', $originalDriver);
        config()->set('session.table', $originalTable);
    }
});

it('clears the remember token of the user', function () {
    /** @var TestCase $this */
    $user = cancelTestUser();
    $user->forceFill(['remember_token' => 'abc'])->save();
    expect($user->refresh()->getAttribute('remember_token'))->toBe('abc');

    $change = cancelTestChange($user);

    $action = app(CancelEmailChangeAction::class);
    $action($change->getKey());

    expect($user->refresh()->getAttribute('remember_token'))->toBeNull();
});

it('deletes the password reset token created before the call', function () {
    /** @var TestCase $this */
    $user = cancelTestUser();
    $change = cancelTestChange($user);

    $old = Password::createToken($user);
    expect(Password::tokenExists($user, $old))->toBeTrue();

    $action = app(CancelEmailChangeAction::class);
    $action($change->getKey());

    expect(Password::tokenExists($user, $old))->toBeFalse();
});

it('sends a reset mail to the old address', function () {
    /** @var TestCase $this */
    Notification::fake();

    $user = cancelTestUser();
    $change = cancelTestChange($user);

    $action = app(CancelEmailChangeAction::class);
    $action($change->getKey());

    Notification::assertSentTo($user, ResetPassword::class);
});

it('sends no reset mail to a suspended user and still deletes the change, ends the sessions and deletes the token', function () {
    /** @var TestCase $this */
    Notification::fake();

    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = cancelTestUser();
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'suspended_'.$user->getKey(),
            'suspended_at' => now(),
        ]);

        $change = cancelTestChange($user);
        cancelTestInsertSession('session_suspended', $user);
        $oldToken = Password::createToken($user);
        expect(Password::tokenExists($user, $oldToken))->toBeTrue();

        $action = app(CancelEmailChangeAction::class);
        $action($change->getKey());

        Notification::assertNothingSent();
        expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse()
            ->and(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0)
            ->and(Password::tokenExists($user, $oldToken))->toBeFalse();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});

it('dispatches EmailChangeCancelled with the user key and the new address', function () {
    /** @var TestCase $this */
    Event::fake([EmailChangeCancelled::class]);

    $user = cancelTestUser();
    $change = cancelTestChange($user);

    $action = app(CancelEmailChangeAction::class);
    $action($change->getKey());

    Event::assertDispatched(
        EmailChangeCancelled::class,
        fn (EmailChangeCancelled $e): bool => $e->userId === $user->getKey() && $e->newEmail === 'new@example.test',
    );
});

it('sends no reset mail when the reset passwords feature of Fortify is off but still ends the sessions and deletes the change', function () {
    /** @var TestCase $this */
    Notification::fake();

    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    $features = config('fortify.features', []);
    $filteredFeatures = array_values(array_filter($features, fn ($f) => $f !== Features::resetPasswords()));
    config()->set('fortify.features', $filteredFeatures);

    try {
        $user = cancelTestUser();
        $change = cancelTestChange($user);
        cancelTestInsertSession('session_no_reset', $user);

        $action = app(CancelEmailChangeAction::class);
        $action($change->getKey());

        Notification::assertNothingSent();
        expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse()
            ->and(DB::table('sessions')->where('user_id', $user->getKey())->count())->toBe(0);
    } finally {
        config()->set('session.driver', $originalDriver);
        config()->set('fortify.features', $features);
    }
});
