<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Studeo\Identity\Actions\ListEmailChangesAction;
use Studeo\Identity\Data\EmailChangeData;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function listChangesAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function listChangesRow(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'new-'.uniqid().'@example.com',
        'old_email' => 'old-'.uniqid().'@example.com',
        'requested_at' => '2026-11-01 09:00:00',
        'confirmed_at' => '2026-11-01 09:00:00',
        'apply_after' => '2026-11-01 09:00:00',
        'applied_at' => '2026-11-01 09:00:00',
    ], $attributes));

    return $change;
}

it('lists the applied changes of the user, newest first', function () {
    $admin = listChangesAdmin();
    $target = HostUser::factory()->create();
    listChangesRow($target, ['old_email' => 'a@example.com', 'new_email' => 'b@example.com', 'applied_at' => '2026-11-01 09:00:00']);
    listChangesRow($target, ['old_email' => 'c@example.com', 'new_email' => 'd@example.com', 'applied_at' => '2026-11-03 09:00:00']);
    listChangesRow($target, ['old_email' => 'b@example.com', 'new_email' => 'c@example.com', 'applied_at' => '2026-11-02 09:00:00']);

    $list = app(ListEmailChangesAction::class)($admin, $target);

    expect($list)->toHaveCount(3)
        ->and($list[0])->toBeInstanceOf(EmailChangeData::class)
        ->and($list[0]->oldEmail)->toBe('c@example.com')
        ->and($list[0]->newEmail)->toBe('d@example.com')
        ->and($list[0]->changedAt)->toBe('2026-11-03T09:00:00+00:00')
        ->and($list[1]->newEmail)->toBe('c@example.com')
        ->and($list[2]->oldEmail)->toBe('a@example.com');
});

it('breaks a tie of the apply time by the newest row first', function () {
    $admin = listChangesAdmin();
    $target = HostUser::factory()->create();
    listChangesRow($target, ['new_email' => 'first@example.com']);
    listChangesRow($target, ['new_email' => 'second@example.com']);

    $list = app(ListEmailChangesAction::class)($admin, $target);

    expect([$list[0]->newEmail, $list[1]->newEmail])->toBe(['second@example.com', 'first@example.com']);
});

it('leaves out the open change of the user and the changes of other users', function () {
    $admin = listChangesAdmin();
    $target = HostUser::factory()->create();
    $other = HostUser::factory()->create();
    listChangesRow($target, ['applied_at' => null]);
    listChangesRow($other, ['new_email' => 'other@example.com']);
    listChangesRow($target, ['new_email' => 'mine@example.com']);

    $list = app(ListEmailChangesAction::class)($admin, $target);

    expect($list)->toHaveCount(1)
        ->and($list[0]->newEmail)->toBe('mine@example.com');
});

it('answers an empty list for a user without history', function () {
    $admin = listChangesAdmin();
    $target = HostUser::factory()->create();

    expect(app(ListEmailChangesAction::class)($admin, $target))->toBe([]);
});

it('refuses an actor who is not the administrator, the administrator themselves and an administrator target', function (string $case) {
    $admin = listChangesAdmin();
    $target = HostUser::factory()->create();

    $actor = $case === 'ordinary user' ? HostUser::factory()->create() : $admin;

    if ($case === 'oneself') {
        $target = $admin;
    }

    if ($case === 'administrator target') {
        $target = listChangesAdmin();
    }

    listChangesRow($target);
    $caught = null;

    try {
        app(ListEmailChangesAction::class)($actor, $target);
    } catch (AuthorizationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AuthorizationException::class);
})->with([
    'ordinary user' => ['ordinary user'],
    'oneself' => ['oneself'],
    'administrator target' => ['administrator target'],
]);
