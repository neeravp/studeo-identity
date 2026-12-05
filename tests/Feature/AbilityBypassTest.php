<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Actions\AssignRoleAction;
use Studeo\Identity\Actions\HandOverAdministratorAction;
use Studeo\Identity\Actions\RevokeRoleAction;
use Studeo\Identity\Actions\UnmapRoleAbilityAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Policies\AbilityBypass;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

class BypassTestTargetModel {}

class BypassTestTargetPolicy
{
    public function view(Authenticatable $user, BypassTestTargetModel $target): bool
    {
        return false;
    }
}

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
    app(AbilityRegistry::class)->register(['forum.topics.pin', 'forum.topics.move', 'blog.posts.publish']);
});

function createBypassAdministrator(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function createBypassUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

it('allows an ability that a role of the user maps when the catalogue lists it', function () {
    $user = createBypassUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());

    RoleAbility::query()->create([
        'role_id' => $role->id,
        'ability' => 'forum.topics.pin',
    ]);

    expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue();
});

it('has no opinion about an ability that no role of the user maps', function () {
    $user = createBypassUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());

    RoleAbility::query()->create([
        'role_id' => $role->id,
        'ability' => 'forum.topics.pin',
    ]);

    Gate::define('forum.topics.delete', fn () => false);

    expect(Gate::forUser($user)->allows('forum.topics.delete'))->toBeFalse()
        ->and(app(AbilityBypass::class)($user, 'forum.topics.delete'))->toBeNull();
});

it('does not build the catalogue for a user whose roles map no abilities', function () {
    app(AbilityRegistry::class)->register(function (): array {
        throw new RuntimeException('the catalogue must not be built');
    });

    $user = createBypassUser();

    expect(app(AbilityBypass::class)($user, 'test.anything'))->toBeNull();
});

it('lets the definition decide when the bypass has no opinion and never denies', function () {
    $user = createBypassUser();

    Gate::define('test.allowed', fn () => true);
    Gate::define('test.denied', fn () => false);

    $bypass = app(AbilityBypass::class);

    expect(Gate::forUser($user)->allows('test.allowed'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('test.denied'))->toBeFalse()
        ->and($bypass($user, 'test.allowed'))->toBeNull()
        ->and($bypass($user, 'test.denied'))->toBeNull();
});

it('ignores a mapping for an ability that is not in the catalogue', function () {
    $user = createBypassUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());

    RoleAbility::query()->create([
        'role_id' => $role->id,
        'ability' => 'uncatalogued.ability',
    ]);

    expect(app(AbilityCatalogue::class)->has('uncatalogued.ability'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('uncatalogued.ability'))->toBeFalse()
        ->and(app(AbilityBypass::class)($user, 'uncatalogued.ability'))->toBeNull();
});

it('allows every ability to the global administrator, defined or not', function (string $ability, bool $defined) {
    if ($defined) {
        Gate::define($ability, fn () => false);
    }

    $admin = createBypassAdministrator();

    expect(Gate::forUser($admin)->allows($ability))->toBeTrue()
        ->and(app(AbilityBypass::class)($admin, $ability))->toBeTrue();
})->with([
    'defined as false' => ['custom.denied', true],
    'nobody defined' => ['custom.undefined', false],
]);

it('does not open any ability of Identity for the global administrator', function (string $ability) {
    $admin = createBypassAdministrator();
    $ordinaryUser = createBypassUser();
    $otherUser = createBypassUser();

    $bypass = app(AbilityBypass::class);
    expect($bypass($admin, $ability))->toBeNull();

    $arguments = match ($ability) {
        'identity.update-account-details', 'identity.update-profile', 'identity.update-password', 'Identity.Update-Password' => [$otherUser],
        'identity.has-role' => ['editor'],
        'identity.assign-role' => [$otherUser, 'editor'],
        'identity.suspend-user', 'identity.delete-user' => [$admin],
        default => [],
    };

    expect(Gate::forUser($ordinaryUser)->allows($ability, $arguments))->toBeFalse();

    if (in_array($ability, ['identity.update-account-details', 'identity.update-profile', 'identity.update-password', 'Identity.Update-Password', 'identity.anything', 'identity.suspend-user', 'identity.delete-user'], true)) {
        expect(Gate::forUser($admin)->allows($ability, $arguments))->toBeFalse();
    }
})->with([
    'identity.update-account-details',
    'identity.update-profile',
    'identity.update-password',
    'identity.manage-roles',
    'identity.has-role',
    'identity.assign-role',
    'identity.anything',
    'Identity.Update-Password',
    'identity.suspend-user',
    'identity.delete-user',
]);

it('does not open an ability of Identity through a mapping row written directly into the table', function () {
    $user = createBypassUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());

    RoleAbility::query()->create([
        'role_id' => $role->id,
        'ability' => 'identity.update-password',
    ]);
    RoleAbility::query()->create([
        'role_id' => $role->id,
        'ability' => 'identity.manage-roles',
    ]);

    $otherUser = createBypassUser();

    $roleAbilityQueries = 0;
    DB::listen(function ($query) use (&$roleAbilityQueries) {
        if (str_contains($query->sql, 'role_ability')) {
            $roleAbilityQueries++;
        }
    });

    expect(Gate::forUser($user)->allows('identity.update-password', $otherUser))->toBeFalse()
        ->and(Gate::forUser($user)->allows('identity.manage-roles'))->toBeFalse()
        ->and($roleAbilityQueries)->toBe(0);
});

it('keeps the global administrator out of the password and the details of another user', function () {
    $admin = createBypassAdministrator();
    $other = createBypassUser();

    expect(Gate::forUser($admin)->allows('identity.update-password', $other))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('identity.update-account-details', $other))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('identity.update-password', $admin))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('identity.update-account-details', $admin))->toBeTrue();
});

it('does not make the global administrator hold other roles', function () {
    $admin = createBypassAdministrator();

    expect(Gate::forUser($admin)->allows('identity.has-role', 'editor'))->toBeFalse()
        ->and(Gate::forUser($admin)->allows('forum.topics.pin'))->toBeTrue();
});

it('allows a user who holds several roles the abilities of each role', function () {
    $user = createBypassUser();
    $roleA = Role::firstOrCreate(['slug' => 'role-a'], ['name' => 'Role A']);
    $roleB = Role::firstOrCreate(['slug' => 'role-b'], ['name' => 'Role B']);

    $roleA->users()->attach($user->getKey());
    $roleB->users()->attach($user->getKey());

    RoleAbility::query()->create(['role_id' => $roleA->id, 'ability' => 'forum.topics.pin']);
    RoleAbility::query()->create(['role_id' => $roleB->id, 'ability' => 'blog.posts.publish']);

    expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('blog.posts.publish'))->toBeTrue();
});

it('finds the global administrator by the configured role slug', function () {
    config()->set('identity.owner_role', 'owner');

    $owner = createBypassAdministrator('owner');
    $admin = createBypassUser();
    $adminRole = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    $adminRole->users()->attach($admin->getKey());

    expect(Gate::forUser($owner)->allows('custom.undefined'))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('custom.undefined'))->toBeFalse();
});

it('refuses a guest', function () {
    $queryCount = 0;
    DB::listen(function () use (&$queryCount) {
        $queryCount++;
    });

    expect(Gate::forUser(null)->allows('forum.topics.pin'))->toBeFalse()
        ->and($queryCount)->toBe(0);
});

it('asks the database once for the administrator fact and once for the mapped abilities however many abilities a user is checked for in a request', function () {
    $user = createBypassUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    $matchedQueries = 0;
    DB::listen(function ($query) use (&$matchedQueries) {
        if (str_contains($query->sql, 'roles') || str_contains($query->sql, 'role_user') || str_contains($query->sql, 'role_ability')) {
            $matchedQueries++;
        }
    });

    for ($i = 0; $i < 10; $i++) {
        Gate::forUser($user)->allows('forum.topics.pin');
    }

    expect($matchedQueries)->toBe(2);
});

it('asks the database again in the next request', function () {
    $user = createBypassUser();

    expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeFalse();

    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $role->users()->attach($user->getKey());
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    $application = app();
    assert($application instanceof Application);
    $application->forgetScopedInstances();

    expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue();
});

it('forgets a user\'s authority within the request when a role is assigned, revoked or a mapping changes', function (string $actionType) {
    $admin = createBypassAdministrator();
    $user = createBypassUser();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    if ($actionType === 'assign') {
        RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
        expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeFalse();
        app(AssignRoleAction::class)($admin, $user, $role->slug);
        expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue();
    } elseif ($actionType === 'revoke') {
        $role->users()->attach($user->getKey());
        RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
        expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue();
        app(RevokeRoleAction::class)($admin, $user, $role->slug);
        expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeFalse();
    } else {
        $role->users()->attach($user->getKey());
        RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
        expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue();
        app(UnmapRoleAbilityAction::class)($admin, $role, 'forum.topics.pin');
        expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeFalse();
    }
})->with(['assign', 'revoke', 'unmap']);

it('does not carry the authority of one user over to another user in the same request', function () {
    $admin = createBypassAdministrator();
    $plain = createBypassUser();

    expect(Gate::forUser($admin)->allows('custom.undefined'))->toBeTrue()
        ->and(Gate::forUser($plain)->allows('custom.undefined'))->toBeFalse();
});

it('moves the bypass with the handover', function () {
    $admin = createBypassAdministrator();
    $target = createBypassUser();
    $target->forceFill(['email_verified_at' => now()])->save();

    expect(Gate::forUser($admin)->allows('custom.undefined'))->toBeTrue()
        ->and(Gate::forUser($target)->allows('custom.undefined'))->toBeFalse();

    app(HandOverAdministratorAction::class)($admin, $target);

    expect(Gate::forUser($admin)->allows('custom.undefined'))->toBeFalse()
        ->and(Gate::forUser($target)->allows('custom.undefined'))->toBeTrue();
});

it('applies to the authenticated user and to Gate::forUser alike', function () {
    $admin = createBypassAdministrator();

    /** @var TestCase $this */
    $this->actingAs($admin);
    expect(Gate::allows('custom.undefined'))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('custom.undefined'))->toBeTrue();
});

it('applies to a policy method as well as to a defined ability', function () {
    Gate::policy(BypassTestTargetModel::class, BypassTestTargetPolicy::class);
    $model = new BypassTestTargetModel;

    $admin = createBypassAdministrator();
    $user = createBypassUser();

    expect(Gate::forUser($admin)->allows('view', $model))->toBeTrue()
        ->and(Gate::forUser($user)->allows('view', $model))->toBeFalse();
});
