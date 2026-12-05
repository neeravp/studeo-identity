<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Actions\AssignRoleAction;
use Studeo\Identity\Actions\CreateUserAction;
use Studeo\Identity\Actions\RevokeRoleAction;
use Studeo\Identity\Actions\SyncRolesAction;
use Studeo\Identity\Data\CreateUserInput;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Exceptions\OwnerRoleException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

function slugInputCreateAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function slugInputCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function slugInputCreateRole(string $slug): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
}

it('lets the administrator assign a role named with capitals or spaces and dispatches the event with the stored slug', function (string $typed) {
    Event::fake([UserRoleAssigned::class]);

    $admin = slugInputCreateAdmin();
    slugInputCreateRole('editor');
    $target = slugInputCreateUser();

    app(AssignRoleAction::class)($admin, $target, $typed);

    $target->refresh();
    expect($target->hasRole('editor'))->toBeTrue();
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->roleSlug === 'editor');
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
    'both' => [' EDITOR '],
]);

it('lets the administrator revoke a role named with capitals or spaces', function (string $typed) {
    Event::fake([UserRoleRevoked::class]);

    $admin = slugInputCreateAdmin();
    $target = slugInputCreateUser();
    slugInputCreateRole('editor')->users()->attach($target->getKey());

    app(RevokeRoleAction::class)($admin, $target, $typed);

    $target->refresh();
    expect($target->hasRole('editor'))->toBeFalse();
    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'editor');
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
    'both' => [' EDITOR '],
]);

it('refuses to revoke the owner role from its last holder when the slug is typed with capitals or spaces', function (string $typed) {
    Event::fake([UserRoleRevoked::class]);

    $admin = slugInputCreateAdmin();

    expect(fn () => app(RevokeRoleAction::class)($admin, $admin, $typed))
        ->toThrow(LastOwnerException::class);

    $admin->refresh();
    expect($admin->hasRole('admin'))->toBeTrue();
    Event::assertNotDispatched(UserRoleRevoked::class);
})->with([
    'capitals' => ['Admin'],
    'spaces around it' => [' admin '],
]);

it('syncs roles named with capitals or spaces, merges a role typed twice and dispatches the events with the stored slugs', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $admin = slugInputCreateAdmin();
    $user = slugInputCreateUser();
    slugInputCreateRole('editor');
    slugInputCreateRole('reviewer');
    slugInputCreateRole('author')->users()->attach($user->getKey());

    app(SyncRolesAction::class)($admin, $user, ['Editor', ' editor', ' REVIEWER ']);

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue()
        ->and($user->hasRole('reviewer'))->toBeTrue()
        ->and($user->hasRole('author'))->toBeFalse()
        ->and($user->roles()->count())->toBe(2);

    Event::assertDispatched(UserRoleAssigned::class, 2);
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->roleSlug === 'editor');
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->roleSlug === 'reviewer');
    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'author');
});

it('refuses a sync that names the owner role with capitals or spaces when the user does not hold it', function (string $typed) {
    $admin = slugInputCreateAdmin();
    $user = slugInputCreateUser();
    slugInputCreateRole('editor');

    expect(fn () => app(SyncRolesAction::class)($admin, $user, ['editor', $typed]))
        ->toThrow(OwnerRoleException::class);

    $user->refresh();
    expect($user->roles()->count())->toBe(0);
})->with([
    'capitals' => ['Admin'],
    'spaces around it' => [' admin '],
]);

it('invites a user with roles named with capitals or spaces and attaches each stored role once', function () {
    Notification::fake();

    $admin = slugInputCreateAdmin();
    slugInputCreateRole('editor');
    slugInputCreateRole('member');
    $input = CreateUserInput::fromValidated([
        'name' => 'Invited User',
        'email' => 'invited@example.com',
        'roles' => ['Editor', ' editor ', ' MEMBER'],
    ]);

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, $input);

    expect($user->hasRole('editor'))->toBeTrue()
        ->and($user->hasRole('member'))->toBeTrue()
        ->and($user->roles()->count())->toBe(2);
});

it('refuses to invite a user with the owner role named with capitals or spaces', function (string $typed) {
    Notification::fake();

    $admin = slugInputCreateAdmin();
    $input = CreateUserInput::fromValidated([
        'name' => 'Invited User',
        'email' => 'invited@example.com',
        'roles' => [$typed],
    ]);

    expect(fn () => app(CreateUserAction::class)($admin, $input))
        ->toThrow(OwnerRoleException::class);

    expect(HostUser::query()->where('email', 'invited@example.com')->exists())->toBeFalse();
})->with([
    'capitals' => ['Admin'],
    'spaces around it' => [' admin '],
]);
