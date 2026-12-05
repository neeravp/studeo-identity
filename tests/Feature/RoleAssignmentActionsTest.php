<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\AssignRoleAction;
use Studeo\Identity\Actions\RevokeRoleAction;
use Studeo\Identity\Actions\SyncRolesAction;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function roleAssignmentActionsCreateAdmin(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function roleAssignmentActionsCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function roleAssignmentActionsCreateRole(string $slug, string $name = ''): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => $name !== '' ? $name : ucfirst($slug)]);
}

it('refuses a user who does not hold the owner role, changes nothing and dispatches no event', function (string $actionType) {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $member = roleAssignmentActionsCreateUser();
    $manager = roleAssignmentActionsCreateRole('manager', 'Manager');
    $manager->users()->attach($member->getKey());

    roleAssignmentActionsCreateRole('author', 'Author');
    $target = roleAssignmentActionsCreateUser();

    if ($actionType === 'assign') {
        expect(fn () => app(AssignRoleAction::class)($member, $target, 'author'))
            ->toThrow(AuthorizationException::class);
        $target->refresh();
        expect($target->hasRole('author'))->toBeFalse();
        Event::assertNotDispatched(UserRoleAssigned::class);
    } else {
        $author = Role::query()->where('slug', 'author')->firstOrFail();
        $author->users()->attach($target->getKey());

        expect(fn () => app(RevokeRoleAction::class)($member, $target, 'author'))
            ->toThrow(AuthorizationException::class);
        $target->refresh();
        expect($target->hasRole('author'))->toBeTrue();
        Event::assertNotDispatched(UserRoleRevoked::class);
    }
})->with(['assign', 'revoke']);

it('answers a user who does not hold the owner role and names a role that does not exist with an authorisation failure, and the owner with RoleNotFoundException', function () {
    $admin = roleAssignmentActionsCreateAdmin();
    $member = roleAssignmentActionsCreateUser();
    $manager = roleAssignmentActionsCreateRole('manager', 'Manager');
    $manager->users()->attach($member->getKey());

    $target = roleAssignmentActionsCreateUser();

    expect(fn () => app(AssignRoleAction::class)($member, $target, 'nonexistent-role'))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(AssignRoleAction::class)($admin, $target, 'nonexistent-role'))
        ->toThrow(RoleNotFoundException::class);
});

it('carries the id of the global administrator on both events when the administrator acts', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $admin = roleAssignmentActionsCreateAdmin();
    $editor = roleAssignmentActionsCreateRole('editor', 'Editor');
    $target = roleAssignmentActionsCreateUser();

    app(AssignRoleAction::class)($admin, $target, 'editor');

    Event::assertDispatched(UserRoleAssigned::class, function (UserRoleAssigned $event) use ($admin, $target) {
        return $event->user->is($target)
            && $event->roleSlug === 'editor'
            && $event->actorId === $admin->getAuthIdentifier();
    });

    app(RevokeRoleAction::class)($admin, $target, 'editor');

    Event::assertDispatched(UserRoleRevoked::class, function (UserRoleRevoked $event) use ($admin, $target) {
        return $event->user->is($target)
            && $event->roleSlug === 'editor'
            && $event->actorId === $admin->getAuthIdentifier();
    });
});

it('leaves the actor id null on an event built without an actor', function () {
    $user = roleAssignmentActionsCreateUser();

    $assigned = new UserRoleAssigned($user, 'x');
    $revoked = new UserRoleRevoked($user, 'x');

    expect($assigned->actorId)->toBeNull()
        ->and($revoked->actorId)->toBeNull();
});

it('keeps SyncRolesAction owner-only and carries the actor id on its events', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $admin = roleAssignmentActionsCreateAdmin();
    $member = roleAssignmentActionsCreateUser();
    $manager = roleAssignmentActionsCreateRole('manager', 'Manager');
    $manager->users()->attach($member->getKey());

    $editor = roleAssignmentActionsCreateRole('editor', 'Editor');
    roleAssignmentActionsCreateRole('reviewer', 'Reviewer');
    roleAssignmentActionsCreateRole('author', 'Author');

    $target = roleAssignmentActionsCreateUser();
    $editor->users()->attach($target->getKey());

    expect(fn () => app(SyncRolesAction::class)($member, $target, ['author']))
        ->toThrow(AuthorizationException::class);

    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(UserRoleRevoked::class);

    app(SyncRolesAction::class)($admin, $target, ['reviewer']);

    Event::assertDispatched(UserRoleRevoked::class, function (UserRoleRevoked $event) use ($admin, $target) {
        return $event->user->is($target)
            && $event->roleSlug === 'editor'
            && $event->actorId === $admin->getAuthIdentifier();
    });

    Event::assertDispatched(UserRoleAssigned::class, function (UserRoleAssigned $event) use ($admin, $target) {
        return $event->user->is($target)
            && $event->roleSlug === 'reviewer'
            && $event->actorId === $admin->getAuthIdentifier();
    });
});

it('dispatches no event when the owner assigns a role the user already holds', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $owner = roleAssignmentActionsCreateAdmin();

    $editor = roleAssignmentActionsCreateRole('editor', 'Editor');

    $target = roleAssignmentActionsCreateUser();
    $editor->users()->attach($target->getKey());

    app(AssignRoleAction::class)($owner, $target, 'editor');

    expect($target->roles()->where('slug', 'editor')->count())->toBe(1);
    Event::assertNotDispatched(UserRoleAssigned::class);
});
