<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function roleAssignmentCreateAdmin(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function roleAssignmentCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function roleAssignmentCreateRole(string $slug, string $name = ''): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => $name !== '' ? $name : ucfirst($slug)]);
}

it('defines the ability', function () {
    expect(Gate::has('identity.assign-role'))->toBeTrue();
});

it('lets the owner assign any role to anybody, roles named like the owner role and themselves included', function (string $slug, Closure $targetResolver) {
    $admin = roleAssignmentCreateAdmin();
    $other = roleAssignmentCreateUser();
    roleAssignmentCreateRole('editor', 'Editor');

    $target = $targetResolver($admin, $other);

    expect(Gate::forUser($admin)->allows('identity.assign-role', [$target, $slug]))->toBeTrue();
})->with([
    'ordinary role' => ['editor', fn (HostUser $admin, HostUser $other): HostUser => $other],
    'administrator role' => ['admin', fn (HostUser $admin, HostUser $other): HostUser => $other],
    'target themselves' => ['editor', fn (HostUser $admin, HostUser $other): HostUser => $admin],
    'target another administrator' => [
        'editor',
        function (HostUser $admin, HostUser $other): HostUser {
            $adminRole = Role::query()->where('slug', 'admin')->firstOrFail();
            $secondAdmin = roleAssignmentCreateUser();
            $adminRole->users()->attach($secondAdmin->getKey());

            return $secondAdmin;
        },
    ],
]);

it('refuses a user who holds no role and a user who holds only other roles', function (string $slug) {
    $userWithNoRole = roleAssignmentCreateUser();
    $userWithOtherRole = roleAssignmentCreateUser();
    roleAssignmentCreateRole('manager', 'Manager')->users()->attach($userWithOtherRole->getKey());

    $target = roleAssignmentCreateUser();
    roleAssignmentCreateRole('editor', 'Editor');

    expect(Gate::forUser($userWithNoRole)->allows('identity.assign-role', [$target, $slug]))->toBeFalse()
        ->and(Gate::forUser($userWithOtherRole)->allows('identity.assign-role', [$target, $slug]))->toBeFalse()
        ->and(Gate::forUser($userWithOtherRole)->allows('identity.assign-role', [$userWithOtherRole, $slug]))->toBeFalse();
})->with([
    'an ordinary role' => 'editor',
    'a slug that names no role' => 'nonexistent-slug',
]);

it('lets only the owner read the assignment target and list the assignable roles to some purpose', function () {
    $owner = roleAssignmentCreateAdmin();
    $member = roleAssignmentCreateUser();
    roleAssignmentCreateRole('manager', 'Manager')->users()->attach($member->getKey());
    $target = roleAssignmentCreateUser();

    expect(Gate::forUser($owner)->allows('identity.show-assignment-target', $target))->toBeTrue()
        ->and(Gate::forUser($member)->allows('identity.show-assignment-target', $target))->toBeFalse()
        ->and(Gate::forUser($member)->allows('identity.list-assignable-roles'))->toBeTrue();
});
