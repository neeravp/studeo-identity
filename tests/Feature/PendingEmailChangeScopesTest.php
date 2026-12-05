<?php

declare(strict_types=1);

use Carbon\Carbon;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * @param  array<string, mixed>  $attributes
 */
function scopeChange(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.com',
        'old_email' => $user->email,
        'requested_at' => now()->subDays(2),
        'confirmed_at' => now()->subDay(),
        'apply_after' => now()->subHour(),
        'applied_at' => null,
    ], $attributes));

    return $change;
}

it('finds a confirmed change whose time has come', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    $user = HostUser::factory()->create();
    $due = scopeChange($user, ['apply_after' => '2026-11-06 10:00:00']);

    expect(PendingEmailChange::query()->due()->pluck('id')->all())->toBe([$due->id]);
});

it('does not find a change that is unconfirmed, not yet due or already applied', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    scopeChange(HostUser::factory()->create(), ['confirmed_at' => null]);
    scopeChange(HostUser::factory()->create(), ['apply_after' => '2026-11-06 10:00:01']);
    scopeChange(HostUser::factory()->create(), ['applied_at' => '2026-11-05 10:00:00']);

    expect(PendingEmailChange::query()->due()->count())->toBe(0);
});

it('finds only unconfirmed rows requested before the cutoff', function () {
    $old = scopeChange(HostUser::factory()->create(), ['confirmed_at' => null, 'apply_after' => null, 'requested_at' => '2026-11-06 09:00:00']);
    scopeChange(HostUser::factory()->create(), ['confirmed_at' => null, 'apply_after' => null, 'requested_at' => '2026-11-06 10:00:00']);
    scopeChange(HostUser::factory()->create(), ['requested_at' => '2026-11-06 09:00:00']);

    $found = PendingEmailChange::query()->unconfirmedBefore(Carbon::parse('2026-11-06 10:00:00'))->pluck('id')->all();

    expect($found)->toBe([$old->id]);
});

it('finds only applied rows applied before the cutoff', function () {
    $oldApplied = scopeChange(HostUser::factory()->create(), ['applied_at' => '2026-11-06 09:00:00']);
    scopeChange(HostUser::factory()->create(), ['applied_at' => '2026-11-06 10:00:00']);
    scopeChange(HostUser::factory()->create(), ['applied_at' => null]);

    $found = PendingEmailChange::query()->appliedBefore(Carbon::parse('2026-11-06 10:00:00'))->pluck('id')->all();

    expect($found)->toBe([$oldApplied->id]);
});

it('finds only applied rows', function () {
    $applied = scopeChange(HostUser::factory()->create(), ['applied_at' => '2026-11-06 09:00:00']);
    scopeChange(HostUser::factory()->create(), ['applied_at' => null]);

    expect(PendingEmailChange::query()->applied()->pluck('id')->all())->toBe([$applied->id]);
});
