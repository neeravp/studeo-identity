<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('defines belongsToMany relationship to Role model through role_user table with timestamps', function () {
    $user = HostUser::factory()->create();
    $role = Role::create(['name' => 'Reviewer', 'slug' => 'reviewer']);

    $user->roles()->attach($role->getKey());

    $relationship = $user->roles();

    expect($relationship)->toBeInstanceOf(BelongsToMany::class)
        ->and($relationship->getTable())->toBe(Tables::name('role_user'))
        ->and($user->roles)->toHaveCount(1)
        ->and($user->roles->first()?->getKey())->toBe($role->getKey());
});

it('evaluates hasRole accurately for assigned, missing, and prefix-sharing slugs', function () {
    $user = HostUser::factory()->create();
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $user->roles()->attach($adminRole->getKey());

    $user->load('roles');

    expect($user->hasRole('admin'))->toBeTrue()
        ->and($user->hasRole('editor'))->toBeFalse()
        ->and($user->hasRole('admin-super'))->toBeFalse()
        ->and($user->hasRole('adm'))->toBeFalse();
});
