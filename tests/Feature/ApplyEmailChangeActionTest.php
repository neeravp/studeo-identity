<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Actions\ApplyEmailChangeAction;
use Studeo\Identity\Events\EmailChangeApplied;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\EmailChangeAppliedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * @param  array<string, mixed>  $attributes
 */
function dueChange(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.com',
        'old_email' => $user->email,
        'requested_at' => now()->subDays(2),
        'confirmed_at' => now()->subDay(),
        'apply_after' => now()->subHour(),
    ], $attributes));

    return $change;
}

it('moves the account to the new address and marks it verified when a confirmed change is due', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeTrue();

    $user->refresh();
    expect($user->email)->toBe('new@example.com')
        ->and($user->email_verified_at?->toDateTimeString())->toBe('2026-11-06 10:00:00');
});

it('keeps the row as history with applied_at set and the other columns as they were', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $action($change->getKey());

    $change->refresh();
    expect($change->applied_at?->toDateTimeString())->toBe('2026-11-06 10:00:00')
        ->and($change->new_email)->toBe('new@example.com')
        ->and($change->old_email)->toBe('old@example.com')
        ->and($change->confirmed_at?->toDateTimeString())->toBe('2026-11-05 10:00:00');
});

it('does nothing for a change that was never confirmed', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();
    Event::fake([EmailChangeApplied::class, EmailChangeCancelled::class]);

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user, ['confirmed_at' => null, 'apply_after' => now()->subHour()]);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeFalse();

    $user->refresh();
    $change->refresh();
    expect($user->email)->toBe('old@example.com')
        ->and($change->applied_at)->toBeNull();

    Notification::assertNothingSent();
    Event::assertNotDispatched(EmailChangeApplied::class);
});

it('does nothing before the cooling-off period has ended', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();
    Event::fake([EmailChangeApplied::class, EmailChangeCancelled::class]);

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user, ['apply_after' => now()->addMinute()]);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeFalse();

    $user->refresh();
    $change->refresh();
    expect($user->email)->toBe('old@example.com')
        ->and($change->applied_at)->toBeNull();

    Notification::assertNothingSent();
    Event::assertNotDispatched(EmailChangeApplied::class);
});

it('applies a change whose cooling-off period ends exactly now', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user, ['apply_after' => now()]);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeTrue();

    $user->refresh();
    expect($user->email)->toBe('new@example.com');
});

it('does nothing for a change that is already applied', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();
    Event::fake([EmailChangeApplied::class, EmailChangeCancelled::class]);

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $appliedTime = now()->subHour();
    $change = dueChange($user, ['applied_at' => $appliedTime]);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeFalse();

    $user->refresh();
    $change->refresh();
    expect($user->email)->toBe('old@example.com')
        ->and($change->applied_at?->toDateTimeString())->toBe($appliedTime->toDateTimeString());

    Notification::assertNothingSent();
    Event::assertNotDispatched(EmailChangeApplied::class);
});

it('does nothing for a suspended user and keeps the change pending', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_user',
        'suspended_at' => now(),
    ]);

    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeFalse();

    $user->refresh();
    $change->refresh();
    expect($user->email)->toBe('old@example.com')
        ->and($change->applied_at)->toBeNull()
        ->and($change->exists)->toBeTrue();
});

it('refuses the address when another user has taken it meanwhile, deletes the change and dispatches EmailChangeCancelled', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();
    Event::fake([EmailChangeApplied::class, EmailChangeCancelled::class]);

    HostUser::factory()->create(['email' => 'new@example.com']);

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $result = $action($change->getKey());

    expect($result)->toBeFalse();

    $user->refresh();
    expect($user->email)->toBe('old@example.com');
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse();

    Event::assertDispatched(
        EmailChangeCancelled::class,
        fn (EmailChangeCancelled $e): bool => $e->userId === $user->getKey() && $e->newEmail === 'new@example.com'
    );
    Event::assertNotDispatched(EmailChangeApplied::class);
    Notification::assertNothingSent();
});

it('gives the address to the first of two users whose due changes name it and cancels the second', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $firstUser */
    $firstUser = HostUser::factory()->create(['email' => 'first@example.com', 'email_verified_at' => null]);
    $firstChange = dueChange($firstUser, ['new_email' => 'shared@example.com']);

    /** @var HostUser $secondUser */
    $secondUser = HostUser::factory()->create(['email' => 'second@example.com', 'email_verified_at' => null]);
    $secondChange = dueChange($secondUser, ['new_email' => 'shared@example.com']);

    $action = app(ApplyEmailChangeAction::class);

    $firstResult = $action($firstChange->getKey());
    $secondResult = $action($secondChange->getKey());

    expect($firstResult)->toBeTrue()
        ->and($secondResult)->toBeFalse();

    $firstUser->refresh();
    $secondUser->refresh();

    expect($firstUser->email)->toBe('shared@example.com')
        ->and($secondUser->email)->toBe('second@example.com');

    expect(PendingEmailChange::query()->whereKey($secondChange->getKey())->exists())->toBeFalse();
});

it('mails the old and the new address, queued', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $action($change->getKey());

    Notification::assertSentOnDemand(
        EmailChangeAppliedNotification::class,
        function ($notification, array $channels, $notifiable): bool {
            return $notification instanceof ShouldQueue
                && $notification instanceof EmailChangeAppliedNotification
                && $notifiable->routes['mail'] === 'old@example.com'
                && $notification->oldEmail === 'old@example.com'
                && $notification->newEmail === 'new@example.com';
        }
    );

    Notification::assertSentOnDemand(
        EmailChangeAppliedNotification::class,
        function ($notification, array $channels, $notifiable): bool {
            return $notification instanceof ShouldQueue
                && $notification instanceof EmailChangeAppliedNotification
                && $notifiable->routes['mail'] === 'new@example.com'
                && $notification->oldEmail === 'old@example.com'
                && $notification->newEmail === 'new@example.com';
        }
    );
});

it('dispatches EmailChangeApplied with the user key and both addresses', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Event::fake([EmailChangeApplied::class, EmailChangeCancelled::class]);

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $action($change->getKey());

    Event::assertDispatched(
        EmailChangeApplied::class,
        fn (EmailChangeApplied $e): bool => $e->userId === $user->getKey()
            && $e->oldEmail === 'old@example.com'
            && $e->newEmail === 'new@example.com'
    );
});

it('leaves the remember token and the sessions of the user alone', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $user->forceFill(['remember_token' => 'abc'])->save();

    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $action($change->getKey());

    $user->refresh();
    expect($user->getRawOriginal('remember_token'))->toBe('abc');
});

it('applies only the change that was named', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $otherUser */
    $otherUser = HostUser::factory()->create(['email' => 'other@example.com', 'email_verified_at' => null]);
    $otherChange = dueChange($otherUser, ['new_email' => 'other-new@example.com']);

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = dueChange($user);

    $action = app(ApplyEmailChangeAction::class);
    $action($change->getKey());

    $otherUser->refresh();
    $otherChange->refresh();
    expect($otherChange->applied_at)->toBeNull()
        ->and($otherUser->email)->toBe('other@example.com');
});

it('answers false for an unknown id and throws nothing', function () {
    $action = app(ApplyEmailChangeAction::class);
    $result = $action(999999);

    expect($result)->toBeFalse();
});
