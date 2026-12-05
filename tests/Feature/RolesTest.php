<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\AssignRoleAction;
use Studeo\Identity\Actions\RevokeRoleAction;
use Studeo\Identity\Actions\SyncRolesAction;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Exceptions\OwnerRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Concerns\HasRoles;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('assigns a role to a user by slug and fires a UserRoleAssigned event', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    Role::create(['name' => 'Editor', 'slug' => 'editor']);

    app(AssignRoleAction::class)($admin, $user, 'editor');

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue();

    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->user->is($user) && $event->roleSlug === 'editor');
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('revokes a role from a user by slug and fires a UserRoleRevoked event', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    app(RevokeRoleAction::class)($admin, $user, 'editor');

    $user->refresh();
    expect($user->hasRole('editor'))->toBeFalse();

    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->user->is($user) && $event->roleSlug === 'editor');
});

it('syncs roles for a user by slug removing unspecified roles', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $reviewerRole = Role::create(['name' => 'Reviewer', 'slug' => 'reviewer']);
    Role::create(['name' => 'Author', 'slug' => 'author']);

    $editorRole->users()->attach($user->getKey());
    $reviewerRole->users()->attach($user->getKey());

    app(SyncRolesAction::class)($admin, $user, ['reviewer', 'author']);

    $user->refresh();

    expect($user->hasRole('reviewer'))->toBeTrue()
        ->and($user->hasRole('author'))->toBeTrue()
        ->and($user->hasRole('editor'))->toBeFalse();

    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->user->is($user) && $event->roleSlug === 'editor');
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->user->is($user) && $event->roleSlug === 'author');
    Event::assertNotDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'reviewer');
    Event::assertNotDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->roleSlug === 'reviewer');
    Event::assertDispatched(UserRoleRevoked::class, 1);
    Event::assertDispatched(UserRoleAssigned::class, 1);
});

it('throws a RoleNotFoundException when attempting to assign a nonexistent role slug', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();

    expect(fn () => app(AssignRoleAction::class)($admin, $user, 'nonexistent'))
        ->toThrow(RoleNotFoundException::class);
});

it('never creates a missing role implicitly during assignment or lookup', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();

    $initialCount = Role::count();

    expect(fn () => app(AssignRoleAction::class)($admin, $user, 'missing-assign'))
        ->toThrow(RoleNotFoundException::class);

    expect(fn () => app(RevokeRoleAction::class)($admin, $user, 'missing-revoke'))
        ->toThrow(RoleNotFoundException::class);

    expect(fn () => app(SyncRolesAction::class)($admin, $user, ['missing-sync']))
        ->toThrow(RoleNotFoundException::class);

    expect(Role::count())->toBe($initialCount);
});

it('assigns and checks roles strictly by configured slug without hard-coded domain methods', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    Role::create(['name' => 'Editor', 'slug' => 'copy-editor']);

    app(AssignRoleAction::class)($admin, $user, 'copy-editor');

    $user->refresh();
    expect($user->hasRole('copy-editor'))->toBeTrue();

    expect(fn () => app(AssignRoleAction::class)($admin, $user, 'Editor'))
        ->toThrow(RoleNotFoundException::class);

    expect($user->hasRole('Editor'))->toBeFalse();

    $reflection = new ReflectionClass(HasRoles::class);
    $methods = array_map(fn (ReflectionMethod $method): string => $method->getName(), $reflection->getMethods(ReflectionMethod::IS_PUBLIC));
    sort($methods);

    expect($methods)->toBe(['hasRole', 'roles']);
});

it('refuses to assign a role when the actor does not hold the admin role', function (Closure $actorResolver) {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $actor = $actorResolver();
    $user = HostUser::factory()->create();
    Role::create(['name' => 'Editor', 'slug' => 'editor']);

    expect(fn () => app(AssignRoleAction::class)($actor, $user, 'editor'))
        ->toThrow(AuthorizationException::class);

    expect($user->roles()->where('slug', 'editor')->exists())->toBeFalse();
    Event::assertNotDispatched(UserRoleAssigned::class);
})->with([
    'a user with no role' => fn (): HostUser => HostUser::factory()->create(),
    'a user with another role' => function (): HostUser {
        $user = HostUser::factory()->create();
        $otherRole = Role::create(['name' => 'Reviewer', 'slug' => 'reviewer']);
        $otherRole->users()->attach($user->getKey());

        return $user;
    },
]);

it('refuses to revoke a role when the actor does not hold the admin role', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $actor = HostUser::factory()->create();
    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    expect(fn () => app(RevokeRoleAction::class)($actor, $user, 'editor'))
        ->toThrow(AuthorizationException::class);

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue();
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('refuses to sync roles when the actor does not hold the admin role', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $actor = HostUser::factory()->create();
    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());
    Role::create(['name' => 'Author', 'slug' => 'author']);

    expect(fn () => app(SyncRolesAction::class)($actor, $user, ['author']))
        ->toThrow(AuthorizationException::class);

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue();
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('assigns the owner role when the actor holds the admin role', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();

    app(AssignRoleAction::class)($admin, $user, 'admin');

    $user->refresh();
    expect($user->hasRole('admin'))->toBeTrue();
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->user->is($user) && $event->roleSlug === 'admin');
});

it('does not duplicate the row or fire an event when the user already holds the role', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    app(AssignRoleAction::class)($admin, $user, 'editor');

    expect($user->roles()->where('slug', 'editor')->count())->toBe(1);
    Event::assertNotDispatched(UserRoleAssigned::class);
});

it('fires no event when revoking a role the user does not hold', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    Role::create(['name' => 'Editor', 'slug' => 'editor']);

    app(RevokeRoleAction::class)($admin, $user, 'editor');

    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('revokes an ordinary role from its only holder', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    app(RevokeRoleAction::class)($admin, $user, 'editor');

    $user->refresh();
    expect($user->hasRole('editor'))->toBeFalse();
    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->user->is($user) && $event->roleSlug === 'editor');
});

it('refuses to revoke the owner role from its last holder', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    expect(fn () => app(RevokeRoleAction::class)($admin, $admin, 'admin'))
        ->toThrow(LastOwnerException::class);

    $admin->refresh();
    expect($admin->hasRole('admin'))->toBeTrue();
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('revokes the owner role while another user still holds it', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin1 = HostUser::factory()->create();
    $admin2 = HostUser::factory()->create();
    $adminRole->users()->attach($admin1->getKey());
    $adminRole->users()->attach($admin2->getKey());

    app(RevokeRoleAction::class)($admin1, $admin2, 'admin');

    $admin1->refresh();
    $admin2->refresh();
    expect($admin2->hasRole('admin'))->toBeFalse()
        ->and($admin1->hasRole('admin'))->toBeTrue();

    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->user->is($admin2) && $event->roleSlug === 'admin');
});

it('refuses a sync that names the owner role the user does not hold', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    expect(fn () => app(SyncRolesAction::class)($admin, $user, ['admin', 'editor']))
        ->toThrow(OwnerRoleException::class);

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue()
        ->and($user->hasRole('admin'))->toBeFalse();

    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('leaves the owner role in place when the sync list omits it', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());
    Role::create(['name' => 'Author', 'slug' => 'author']);

    app(SyncRolesAction::class)($admin, $user, ['author']);

    $user->refresh();
    expect($user->hasRole('admin'))->toBeTrue()
        ->and($user->hasRole('editor'))->toBeFalse()
        ->and($user->hasRole('author'))->toBeTrue();
});

it('keeps the owner role that the sync list names when the user already holds it', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());
    Role::create(['name' => 'Author', 'slug' => 'author']);

    app(SyncRolesAction::class)($admin, $user, ['admin', 'author']);

    $user->refresh();
    expect($user->hasRole('admin'))->toBeTrue()
        ->and($user->hasRole('editor'))->toBeFalse()
        ->and($user->hasRole('author'))->toBeTrue();

    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'editor');
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->roleSlug === 'author');
    Event::assertNotDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'admin');
    Event::assertNotDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->roleSlug === 'admin');
});

it('changes nothing when any slug in the sync list is unknown', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());
    Role::create(['name' => 'Author', 'slug' => 'author']);

    expect(fn () => app(SyncRolesAction::class)($admin, $user, ['author', 'unknown-slug']))
        ->toThrow(RoleNotFoundException::class);

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue()
        ->and($user->hasRole('author'))->toBeFalse();

    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('drops every ordinary role and keeps protected ones when the sync list is empty', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());
    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    app(SyncRolesAction::class)($admin, $user, []);

    $user->refresh();
    expect($user->hasRole('admin'))->toBeTrue()
        ->and($user->hasRole('editor'))->toBeFalse();

    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'editor');
    Event::assertNotDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->roleSlug === 'admin');
});

it('treats a repeated slug in the sync list as one', function () {
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();
    Role::create(['name' => 'Editor', 'slug' => 'editor']);

    app(SyncRolesAction::class)($admin, $user, ['editor', 'editor']);

    $user->refresh();
    expect($user->hasRole('editor'))->toBeTrue()
        ->and($user->roles()->where('slug', 'editor')->count())->toBe(1);

    Event::assertDispatched(UserRoleAssigned::class, 1);
});
