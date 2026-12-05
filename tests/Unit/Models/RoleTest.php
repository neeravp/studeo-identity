<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('uses slug as route key name for routing', function () {
    $role = new Role;

    expect($role->getRouteKeyName())->toBe('slug');
});

it('derives table name from configuration via Tables helper', function () {
    $role = new Role;

    expect($role->getTable())->toBe(Tables::name('roles'));

    config()->set('identity.table_prefix', 'test_');
    config()->set('identity.tables.roles', 'custom_roles');

    expect($role->getTable())->toBe('test_custom_roles');
});

it('defines belongsToMany relationship to host user model through role_user table with timestamps', function () {
    $role = Role::factory()->create(['slug' => 'manager', 'name' => 'Manager']);
    $user = HostUser::factory()->create();

    $role->users()->attach($user->getKey());

    $relationship = $role->users();

    expect($relationship)->toBeInstanceOf(BelongsToMany::class)
        ->and($relationship->getTable())->toBe(Tables::name('role_user'))
        ->and($role->users)->toHaveCount(1)
        ->and($role->users->first()?->getKey())->toBe($user->getKey());
});

it('saves valid role records from factory output', function () {
    $role = Role::factory()->create([
        'name' => 'Support Specialist',
        'slug' => 'support-specialist',
        'description' => 'Assists users with account questions',
    ]);

    expect($role->exists)->toBeTrue()
        ->and($role->name)->toBe('Support Specialist')
        ->and($role->slug)->toBe('support-specialist')
        ->and($role->description)->toBe('Assists users with account questions');
});
