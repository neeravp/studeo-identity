<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Studeo\Identity\Actions\ListUsersAction;
use Studeo\Identity\Actions\ShowUserAction;
use Studeo\Identity\Data\AdminUserListItemData;
use Studeo\Identity\Data\UserListInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function showUserAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    $admin = HostUser::factory()->create(['name' => 'Zed Admin', 'email' => 'admin@example.com']);
    $role->users()->attach($admin->getKey());

    return $admin;
}

function showUserRun(HostUser $actor, HostUser $user): AdminUserListItemData
{
    return app(ShowUserAction::class)($actor, $user);
}

it('refuses a signed-in user who does not hold the administrator role', function () {
    showUserAdmin();
    $user = HostUser::factory()->create();

    expect(fn () => showUserRun($user, HostUser::factory()->create()))->toThrow(AuthorizationException::class);
});

it('shows the details of one user with the roles and the open actions', function () {
    $admin = showUserAdmin();
    $bea = HostUser::factory()->create(['name' => 'Beatrice', 'email' => 'bea@example.com', 'email_verified_at' => now()]);
    UserProfile::factory()->create(['user_id' => $bea->getKey(), 'username' => 'bea']);
    Role::firstOrCreate(['slug' => 'writer'], ['name' => 'Writer'])->users()->attach($bea->getKey());

    $item = showUserRun($admin, $bea);

    expect($item->id)->toBe((string) $bea->getKey())
        ->and($item->name)->toBe('Beatrice')
        ->and($item->username)->toBe('bea')
        ->and($item->email)->toBe('bea@example.com')
        ->and($item->emailVerified)->toBeTrue()
        ->and($item->roles)->toBe(['writer'])
        ->and($item->status)->toBe('active')
        ->and($item->can->suspend)->toBeTrue()
        ->and($item->can->reinstate)->toBeFalse()
        ->and($item->can->delete)->toBeTrue()
        ->and($item->can->changeEmail)->toBeTrue();
});

it('shows a user who has no profile as active without a username', function () {
    $admin = showUserAdmin();
    $user = HostUser::factory()->create();

    $item = showUserRun($admin, $user);

    expect($item->username)->toBeNull()
        ->and($item->status)->toBe('active')
        ->and($item->invitationStatus)->toBe('none');
});

it('offers reinstating and not suspending for a suspended user', function () {
    $admin = showUserAdmin();
    $user = HostUser::factory()->create();
    UserProfile::factory()->create(['user_id' => $user->getKey(), 'suspended_at' => now()]);

    $item = showUserRun($admin, $user);

    expect($item->status)->toBe('suspended')
        ->and($item->can->suspend)->toBeFalse()
        ->and($item->can->reinstate)->toBeTrue();
});

it('gives the same description of a user as the list does', function () {
    $admin = showUserAdmin();
    $user = HostUser::factory()->create(['name' => 'Beatrice']);
    UserProfile::factory()->create(['user_id' => $user->getKey(), 'username' => 'bea']);

    $rows = app(ListUsersAction::class)($admin, UserListInput::fromValidated([]))->items();
    $fromList = array_values(array_filter($rows, fn (AdminUserListItemData $item): bool => $item->id === (string) $user->getKey()));

    expect($fromList)->toHaveCount(1)
        ->and(showUserRun($admin, $user)->toArray())->toBe($fromList[0]->toArray());
});
