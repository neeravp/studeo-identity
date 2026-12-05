<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\MapRoleAbilityAction;
use Studeo\Identity\Actions\SyncRoleAbilitiesAction;
use Studeo\Identity\Actions\UnmapRoleAbilityAction;
use Studeo\Identity\Events\RoleAbilitiesMapped;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
    app(AbilityRegistry::class)->register(['forum.topics.pin', 'forum.topics.move', 'blog.posts.publish']);
});

function createAbilityManager(string $slug = 'admin'): HostUser
{
    config()->set('identity.owner_role', $slug);

    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $manager */
    $manager = HostUser::factory()->create();
    $role->users()->attach($manager->getKey());

    return $manager;
}

function createMappableRole(string $slug = 'editor', string $name = 'Editor'): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => $name]);
}

it('maps an ability that is in the catalogue to a role', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    app(MapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');

    expect(RoleAbility::query()->where([
        'role_id' => $role->id,
        'ability' => 'forum.topics.pin',
    ])->exists())->toBeTrue();
});

it('maps the same ability twice without a second row and without a second event', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    Event::fake([RoleAbilitiesMapped::class]);

    app(MapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');
    app(MapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');

    expect(RoleAbility::query()->where([
        'role_id' => $role->id,
        'ability' => 'forum.topics.pin',
    ])->count())->toBe(1);

    Event::assertDispatchedTimes(RoleAbilitiesMapped::class, 1);
});

it('dispatches the abilities mapped event with the attached ability after mapping', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    Event::fake([RoleAbilitiesMapped::class]);

    app(MapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');

    Event::assertDispatched(RoleAbilitiesMapped::class, function (RoleAbilitiesMapped $event) use ($role) {
        return $event->roleId === $role->id
            && $event->slug === $role->slug
            && $event->attached === ['forum.topics.pin']
            && $event->detached === [];
    });
});

it('refuses to map an ability for a user without the administrator role', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $role = createMappableRole();

    expect(fn () => app(MapRoleAbilityAction::class)($user, $role, 'forum.topics.pin'))
        ->toThrow(AuthorizationException::class);
});

it('refuses to map an ability to the owner role', function (string $slug) {
    $manager = createAbilityManager();
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    expect(fn () => app(MapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin'))
        ->toThrow(OwnerRoleDefinitionException::class);
})->with([
    'administrator role' => ['admin'],
]);

it('refuses to map an ability reserved by Identity and says it is reserved', function (string $ability) {
    $manager = createAbilityManager();
    $role = createMappableRole();

    expect(fn () => app(MapRoleAbilityAction::class)($manager, $role, $ability))
        ->toThrow(AbilityNotMappableException::class, 'reserved');

    expect(RoleAbility::query()->where('role_id', $role->id)->count())->toBe(0);
})->with([
    'identity.update-password',
    'identity.manage-roles',
    'identity.anything',
]);

it('refuses to map an ability that is not in the catalogue', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    expect(fn () => app(MapRoleAbilityAction::class)($manager, $role, 'unknown.ability'))
        ->toThrow(AbilityNotMappableException::class);

    expect(RoleAbility::query()->where('role_id', $role->id)->count())->toBe(0);
});

it('unmaps an ability and leaves the other abilities of the role', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.move']);

    app(UnmapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');

    expect(RoleAbility::query()->where(['role_id' => $role->id, 'ability' => 'forum.topics.pin'])->exists())->toBeFalse()
        ->and(RoleAbility::query()->where(['role_id' => $role->id, 'ability' => 'forum.topics.move'])->exists())->toBeTrue();
});

it('changes nothing and dispatches nothing when the ability to unmap is not mapped', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    Event::fake([RoleAbilitiesMapped::class]);

    app(UnmapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');

    Event::assertNotDispatched(RoleAbilitiesMapped::class);
});

it('unmaps an ability that has left the catalogue', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'deprecated.ability']);

    app(UnmapRoleAbilityAction::class)($manager, $role, 'deprecated.ability');

    expect(RoleAbility::query()->where(['role_id' => $role->id, 'ability' => 'deprecated.ability'])->exists())->toBeFalse();
});

it('dispatches the abilities mapped event with the detached ability after unmapping', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    Event::fake([RoleAbilitiesMapped::class]);

    app(UnmapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin');

    Event::assertDispatched(RoleAbilitiesMapped::class, function (RoleAbilitiesMapped $event) use ($role) {
        return $event->roleId === $role->id
            && $event->slug === $role->slug
            && $event->attached === []
            && $event->detached === ['forum.topics.pin'];
    });
});

it('refuses to unmap an ability for a user without the administrator role', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $role = createMappableRole();

    expect(fn () => app(UnmapRoleAbilityAction::class)($user, $role, 'forum.topics.pin'))
        ->toThrow(AuthorizationException::class);
});

it('refuses to unmap an ability from the owner role', function (string $slug) {
    $manager = createAbilityManager();
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    expect(fn () => app(UnmapRoleAbilityAction::class)($manager, $role, 'forum.topics.pin'))
        ->toThrow(OwnerRoleDefinitionException::class);
})->with([
    'administrator role' => ['admin'],
]);

it('syncs the abilities of a role to the given list by adding and removing', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'blog.posts.publish']);

    app(SyncRoleAbilitiesAction::class)($manager, $role, ['forum.topics.move', 'blog.posts.publish']);

    $abilities = RoleAbility::query()->where('role_id', $role->id)->pluck('ability')->sort()->values()->all();

    expect($abilities)->toBe(['blog.posts.publish', 'forum.topics.move']);
});

it('refuses to sync a list that holds an ability that is not in the catalogue and changes nothing', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    expect(fn () => app(SyncRoleAbilitiesAction::class)($manager, $role, ['forum.topics.pin', 'unknown.ability']))
        ->toThrow(AbilityNotMappableException::class);

    expect(RoleAbility::query()->where('role_id', $role->id)->pluck('ability')->all())
        ->toBe(['forum.topics.pin']);
});

it('refuses to sync a list that holds a reserved ability and changes nothing', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    expect(fn () => app(SyncRoleAbilitiesAction::class)($manager, $role, ['forum.topics.pin', 'identity.anything']))
        ->toThrow(AbilityNotMappableException::class, 'reserved');

    expect(RoleAbility::query()->where('role_id', $role->id)->pluck('ability')->all())
        ->toBe(['forum.topics.pin']);
});

it('dispatches nothing when a sync changes nothing', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    Event::fake([RoleAbilitiesMapped::class]);

    app(SyncRoleAbilitiesAction::class)($manager, $role, ['forum.topics.pin']);

    Event::assertNotDispatched(RoleAbilitiesMapped::class);
});

it('dispatches one abilities mapped event with the attached and detached abilities after a sync', function () {
    $manager = createAbilityManager();
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    Event::fake([RoleAbilitiesMapped::class]);

    app(SyncRoleAbilitiesAction::class)($manager, $role, ['forum.topics.move']);

    Event::assertDispatchedTimes(RoleAbilitiesMapped::class, 1);
    Event::assertDispatched(RoleAbilitiesMapped::class, function (RoleAbilitiesMapped $event) use ($role) {
        return $event->roleId === $role->id
            && $event->slug === $role->slug
            && $event->attached === ['forum.topics.move']
            && $event->detached === ['forum.topics.pin'];
    });
});

it('refuses to sync abilities for a user without the administrator role', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $role = createMappableRole();

    expect(fn () => app(SyncRoleAbilitiesAction::class)($user, $role, ['forum.topics.pin']))
        ->toThrow(AuthorizationException::class);
});

it('refuses to sync the abilities of the owner role', function (string $slug) {
    $manager = createAbilityManager();
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    expect(fn () => app(SyncRoleAbilitiesAction::class)($manager, $role, ['forum.topics.pin']))
        ->toThrow(OwnerRoleDefinitionException::class);
})->with([
    'administrator role' => ['admin'],
]);

it('gives a role its mapped abilities through the abilities relation and removes them when the role is deleted', function () {
    $role = createMappableRole();

    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.move']);

    expect($role->abilities)->toHaveCount(2);

    $role->delete();

    expect(RoleAbility::query()->where('role_id', $role->id)->count())->toBe(0);
});

it('reads the table name of the role ability model from the configuration', function () {
    $roleAbility = new RoleAbility;

    expect($roleAbility->getTable())->toBe(Tables::name('role_ability'));

    config()->set('identity.table_prefix', 'test_');
    config()->set('identity.tables.role_ability', 'custom_role_ability');

    expect($roleAbility->getTable())->toBe('test_custom_role_ability');
});
