<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function createUserManager(): HostUser
{
    $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $adminRole->users()->attach($user->getKey());

    return $user;
}

function createManagedUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

it('lets the global administrator suspend and delete an ordinary user', function (string $ability) {
    $admin = createUserManager();
    $target = createManagedUser();

    expect(Gate::forUser($admin)->allows($ability, $target))->toBeTrue();
})->with([
    'identity.suspend-user',
    'identity.delete-user',
]);

it('refuses the abilities to a user who does not hold the administrator role', function (string $ability) {
    createUserManager();
    $user = createManagedUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());
    $target = createManagedUser();

    expect(Gate::forUser($user)->allows($ability, $target))->toBeFalse();
})->with([
    'identity.suspend-user',
    'identity.delete-user',
]);

it('refuses the abilities when the target is the actor', function (string $ability) {
    $admin = createUserManager();

    expect(Gate::forUser($admin)->allows($ability, $admin))->toBeFalse();
})->with([
    'identity.suspend-user',
    'identity.delete-user',
]);

it('refuses the abilities when the target holds the administrator role', function (string $ability) {
    $admin = createUserManager();
    $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $secondAdmin */
    $secondAdmin = HostUser::factory()->create();
    $adminRole->users()->attach($secondAdmin->getKey());

    expect(Gate::forUser($admin)->allows($ability, $secondAdmin))->toBeFalse();
})->with([
    'identity.suspend-user',
    'identity.delete-user',
]);

it('refuses the abilities for a guest', function (string $ability) {
    $target = createManagedUser();

    expect(Gate::allows($ability, $target))->toBeFalse();
})->with([
    'identity.suspend-user',
    'identity.delete-user',
]);

it('defines both abilities', function () {
    expect(Gate::has('identity.suspend-user'))->toBeTrue()
        ->and(Gate::has('identity.delete-user'))->toBeTrue();
});
