<?php

declare(strict_types=1);

use Carbon\Carbon;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('reads its table name from the configuration', function () {
    $pendingEmailChange = new PendingEmailChange;

    expect($pendingEmailChange->getTable())->toBe(Tables::name('pending_email_changes'));

    config()->set('identity.tables.pending_email_changes', 'custom_pending');
    config()->set('identity.table_prefix', 'test_');

    expect($pendingEmailChange->getTable())->toBe('test_custom_pending');
});

it('stores the five timestamps as dates and reads them back as dates', function () {
    $user = HostUser::factory()->create();

    $created = PendingEmailChange::create([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => '2026-11-06 10:00:00',
        'confirmed_at' => '2026-11-06 10:00:00',
        'apply_after' => '2026-11-06 10:00:00',
        'applied_at' => '2026-11-06 10:00:00',
    ]);

    $row = PendingEmailChange::query()->findOrFail($created->id);

    expect($row->requested_at)->not->toBeNull()
        ->and($row->confirmed_at)->not->toBeNull()
        ->and($row->apply_after)->not->toBeNull()
        ->and($row->applied_at)->not->toBeNull()
        ->and($row->requested_at)->toBeInstanceOf(Carbon::class)
        ->and($row->confirmed_at)->toBeInstanceOf(Carbon::class)
        ->and($row->apply_after)->toBeInstanceOf(Carbon::class)
        ->and($row->applied_at)->toBeInstanceOf(Carbon::class)
        ->and($row->requested_at->toDateTimeString())->toBe('2026-11-06 10:00:00');
});

it('fills every column of a request through the model', function () {
    $user = HostUser::factory()->create();

    $created = PendingEmailChange::create([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => '2026-11-06 10:00:00',
    ]);

    $row = PendingEmailChange::query()->findOrFail($created->id);

    expect($row->confirmed_at)->toBeNull()
        ->and($row->apply_after)->toBeNull()
        ->and($row->applied_at)->toBeNull()
        ->and((string) $row->user_id)->toBe((string) $user->getKey());
});
