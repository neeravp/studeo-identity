<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Actions\ConfirmEmailChangeAction;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * @param  array<string, mixed>  $attributes
 */
function confirmTestChange(HostUser $user, array $attributes = []): PendingEmailChange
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

it('sets confirmed_at to now and apply_after five hours later when the cooling-off period is five hours', function () {
    /** @var TestCase $this */
    config()->set('identity.email_change.cooling_off_hours', 5);
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = confirmTestChange($user);

    $action = app(ConfirmEmailChangeAction::class);
    $action($user, $user, $change->getKey());

    $change->refresh();
    expect($change->confirmed_at?->toDateTimeString())->toBe('2026-11-06 10:00:00')
        ->and($change->apply_after?->toDateTimeString())->toBe('2026-11-06 15:00:00');
});

it('sets apply_after equal to confirmed_at when the cooling-off period is 0', function () {
    /** @var TestCase $this */
    config()->set('identity.email_change.cooling_off_hours', 0);
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = confirmTestChange($user);

    $action = app(ConfirmEmailChangeAction::class);
    $action($user, $user, $change->getKey());

    $change->refresh();
    expect($change->confirmed_at?->toDateTimeString())->toBe('2026-11-06 10:00:00')
        ->and($change->apply_after?->toDateTimeString())->toBe('2026-11-06 10:00:00');
});

it('keeps the first confirmed_at and apply_after when the change is confirmed a second time', function () {
    /** @var TestCase $this */
    config()->set('identity.email_change.cooling_off_hours', 5);
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = confirmTestChange($user);

    $action = app(ConfirmEmailChangeAction::class);
    $action($user, $user, $change->getKey());

    $change->refresh();
    $firstConfirmed = $change->confirmed_at?->toDateTimeString();
    $firstApplyAfter = $change->apply_after?->toDateTimeString();

    $this->travel(1)->hours();
    $action($user, $user, $change->getKey());

    $change->refresh();
    expect($change->confirmed_at?->toDateTimeString())->toBe($firstConfirmed)
        ->and($change->apply_after?->toDateTimeString())->toBe($firstApplyAfter);
});

it('refuses a change that belongs to another user with EmailChangeNotPendingException and leaves the row untouched', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $change = confirmTestChange($other);

    $action = app(ConfirmEmailChangeAction::class);

    expect(fn () => $action($user, $user, $change->getKey()))
        ->toThrow(EmailChangeNotPendingException::class);

    $change->refresh();
    expect($change->confirmed_at)->toBeNull();
});

it('refuses a change that is already applied and leaves it untouched', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $change = confirmTestChange($user, ['applied_at' => now()]);

    $action = app(ConfirmEmailChangeAction::class);

    expect(fn () => $action($user, $user, $change->getKey()))
        ->toThrow(EmailChangeNotPendingException::class);

    $change->refresh();
    expect($change->confirmed_at)->toBeNull();
});

it('refuses an unknown id', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    $action = app(ConfirmEmailChangeAction::class);

    expect(fn () => $action($user, $user, 999999))
        ->toThrow(EmailChangeNotPendingException::class);
});

it('refuses to confirm for another user with AuthorizationException and leaves the row untouched', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $change = confirmTestChange($user);

    $action = app(ConfirmEmailChangeAction::class);

    expect(fn () => $action($other, $user, $change->getKey()))
        ->toThrow(AuthorizationException::class);

    $change->refresh();
    expect($change->confirmed_at)->toBeNull();
});

it('applies the change at the confirm when the cooling-off period is 0', function () {
    /** @var TestCase $this */
    config()->set('identity.email_change.cooling_off_hours', 0);
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = confirmTestChange($user, ['new_email' => 'new@example.com']);

    $action = app(ConfirmEmailChangeAction::class);
    $action($user, $user, $change->getKey());

    $user->refresh();
    $change->refresh();
    expect($user->email)->toBe('new@example.com')
        ->and($change->applied_at?->toDateTimeString())->toBe('2026-11-06 10:00:00');
});

it('leaves the address alone at the confirm when the cooling-off period is above 0', function () {
    /** @var TestCase $this */
    config()->set('identity.email_change.cooling_off_hours', 5);
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = confirmTestChange($user, ['new_email' => 'new@example.com']);

    $action = app(ConfirmEmailChangeAction::class);
    $action($user, $user, $change->getKey());

    $user->refresh();
    $change->refresh();
    expect($user->email)->toBe('old@example.com')
        ->and($change->applied_at)->toBeNull();

    Notification::assertNothingSent();
});

it('does not apply a second time when an applied change is confirmed again', function () {
    /** @var TestCase $this */
    config()->set('identity.email_change.cooling_off_hours', 0);
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    Notification::fake();

    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old@example.com', 'email_verified_at' => null]);
    $change = confirmTestChange($user, ['new_email' => 'new@example.com']);

    $action = app(ConfirmEmailChangeAction::class);
    $action($user, $user, $change->getKey());

    expect(fn () => $action($user, $user, $change->getKey()))
        ->toThrow(EmailChangeNotPendingException::class);

    $user->refresh();
    expect($user->email)->toBe('new@example.com');
});
