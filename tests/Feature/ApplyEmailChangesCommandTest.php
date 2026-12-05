<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * @param  array<string, mixed>  $attributes
 */
function commandChange(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'new-'.$user->getKey().'@example.com',
        'old_email' => $user->email,
        'requested_at' => now()->subDays(2),
        'confirmed_at' => now()->subDay(),
        'apply_after' => now()->subHour(),
        'applied_at' => null,
    ], $attributes));

    return $change;
}

it('applies every due change and says how many it applied', function () {
    /** @var TestCase $this */
    Notification::fake();
    $first = HostUser::factory()->create(['email' => 'a@example.com']);
    $second = HostUser::factory()->create(['email' => 'b@example.com']);
    commandChange($first);
    commandChange($second);

    $command = $this->artisan('identity:apply-email-changes');
    assert($command instanceof PendingCommand);
    $command->expectsOutputToContain('Applied 2')->assertSuccessful();
    unset($command);

    expect($first->refresh()->email)->toBe('new-'.$first->getKey().'@example.com')
        ->and($second->refresh()->email)->toBe('new-'.$second->getKey().'@example.com');
});

it('leaves a change that is not yet due and a change that is unconfirmed', function () {
    /** @var TestCase $this */
    Notification::fake();
    $waiting = HostUser::factory()->create(['email' => 'waiting@example.com']);
    $unconfirmed = HostUser::factory()->create(['email' => 'unconfirmed@example.com']);
    commandChange($waiting, ['apply_after' => now()->addHour()]);
    commandChange($unconfirmed, ['confirmed_at' => null, 'apply_after' => null, 'requested_at' => now()]);

    $command = $this->artisan('identity:apply-email-changes');
    assert($command instanceof PendingCommand);
    $command->expectsOutputToContain('Applied 0')->assertSuccessful();
    unset($command);

    expect($waiting->refresh()->email)->toBe('waiting@example.com')
        ->and($unconfirmed->refresh()->email)->toBe('unconfirmed@example.com')
        ->and(PendingEmailChange::query()->count())->toBe(2);
});

it('removes unconfirmed rows older than the confirm window and keeps newer ones', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    config()->set('auth.verification.expire', 60);
    commandChange(HostUser::factory()->create(), ['confirmed_at' => null, 'apply_after' => null, 'requested_at' => '2026-11-06 08:59:59']);
    $kept = commandChange(HostUser::factory()->create(), ['confirmed_at' => null, 'apply_after' => null, 'requested_at' => '2026-11-06 09:30:00']);

    $command = $this->artisan('identity:apply-email-changes');
    assert($command instanceof PendingCommand);
    $command->expectsOutputToContain('removed 1 unconfirmed')->assertSuccessful();
    unset($command);

    expect(PendingEmailChange::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('removes history older than the configured days and keeps newer history', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
    config()->set('identity.email_change.history_days', 90);
    commandChange(HostUser::factory()->create(), ['applied_at' => '2026-08-07 09:59:59']);
    $kept = commandChange(HostUser::factory()->create(), ['applied_at' => '2026-08-08 10:00:00']);

    $command = $this->artisan('identity:apply-email-changes');
    assert($command instanceof PendingCommand);
    $command->expectsOutputToContain('and 1 applied')->assertSuccessful();
    unset($command);

    expect(PendingEmailChange::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('takes no argument or option', function () {
    $definition = Artisan::all()['identity:apply-email-changes']->getDefinition();

    expect($definition->getArguments())->toBe([])
        ->and(array_keys($definition->getOptions()))->not->toContain('user');
});
