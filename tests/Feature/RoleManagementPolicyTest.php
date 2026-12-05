<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('allows managing roles for a holder of the configured admin role', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());

    expect(Gate::forUser($user)->check('identity.manage-roles'))->toBeTrue();
});

it('denies managing roles for a user without the configured admin role', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create();

    expect(Gate::forUser($user)->check('identity.manage-roles'))->toBeFalse();

    $editorRole = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editorRole->users()->attach($user->getKey());

    expect(Gate::forUser($user)->check('identity.manage-roles'))->toBeFalse();
});

it('follows the configured admin role slug', function () {
    config()->set('identity.owner_role', 'site-owner');

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $ownerRole = Role::create(['name' => 'Site Owner', 'slug' => 'site-owner']);

    $admin = HostUser::factory()->create();
    $owner = HostUser::factory()->create();

    $adminRole->users()->attach($admin->getKey());
    $ownerRole->users()->attach($owner->getKey());

    expect(Gate::forUser($admin)->check('identity.manage-roles'))->toBeFalse()
        ->and(Gate::forUser($owner)->check('identity.manage-roles'))->toBeTrue();
});

it('denies managing roles when the configured admin role is empty', function () {
    config()->set('identity.owner_role', '');

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());

    expect(Gate::forUser($user)->check('identity.manage-roles'))->toBeFalse();
});

it('denies managing roles when the configured admin role has a capital letter', function () {
    config()->set('identity.owner_role', 'Admin');

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'Admin']);
    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());

    expect(Gate::forUser($user)->check('identity.manage-roles'))->toBeFalse();
});

it('registers the manage roles ability with the gate without a policy for the host user model', function () {
    expect(Gate::has('identity.manage-roles'))->toBeTrue()
        ->and(Gate::getPolicyFor(HostUser::class))->toBeNull();
});

it('allows the has role ability for a holder of the given slug', function () {
    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    expect(Gate::forUser($user)->check('identity.has-role', 'editor'))->toBeTrue();
});

it('denies the has role ability for a user who does not hold the given slug', function () {
    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $holder = HostUser::factory()->create();
    $role->users()->attach($holder->getKey());

    $user = HostUser::factory()->create();

    expect(Gate::forUser($user)->check('identity.has-role', 'editor'))->toBeFalse();
});

it('registers the has role ability with the gate', function () {
    expect(Gate::has('identity.has-role'))->toBeTrue();
});
