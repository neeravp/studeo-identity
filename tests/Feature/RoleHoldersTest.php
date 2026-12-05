<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Studeo\Identity\Actions\ListRolesAction;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Data\RoleData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function roleHoldersAdmin(): HostUser
{
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->users()->attach($admin->getKey());

    return $admin;
}

function roleHoldersGive(string $slug, int $holders): Role
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

    foreach (HostUser::factory()->count($holders)->create() as $user) {
        $role->users()->attach($user->getKey());
    }

    return $role;
}

it('counts the holders of a role on the data of the role', function () {
    $admin = roleHoldersAdmin();
    $role = roleHoldersGive('editor', 3);

    expect(app(ShowRoleAction::class)($admin, $role)->holders)->toBe(3);
});

it('counts none for a role nobody holds', function () {
    $admin = roleHoldersAdmin();
    $role = Role::firstOrCreate(['slug' => 'empty'], ['name' => 'Empty']);

    expect(app(ShowRoleAction::class)($admin, $role)->holders)->toBe(0);
});

it('counts the holders of every role in the list, the administrator role included', function () {
    $admin = roleHoldersAdmin();
    roleHoldersGive('editor', 2);
    roleHoldersGive('writer', 1);
    Role::firstOrCreate(['slug' => 'empty'], ['name' => 'Empty']);

    $counts = [];

    foreach (app(ListRolesAction::class)($admin) as $data) {
        $counts[$data->slug] = $data->holders;
    }

    expect($counts)->toBe(['admin' => 1, 'editor' => 2, 'empty' => 0, 'writer' => 1]);
});

it('counts a holder once however many roles they hold', function () {
    $admin = roleHoldersAdmin();
    $one = roleHoldersGive('one', 1);
    $two = Role::firstOrCreate(['slug' => 'two'], ['name' => 'Two']);
    $two->users()->attach($one->users()->firstOrFail()->getKey());

    expect(app(ShowRoleAction::class)($admin, $one)->holders)->toBe(1)
        ->and(app(ShowRoleAction::class)($admin, $two)->holders)->toBe(1);
});

it('counts the holders of the whole list with one query', function () {
    /** @var TestCase $this */
    $admin = roleHoldersAdmin();
    roleHoldersGive('one', 2);
    roleHoldersGive('two', 1);
    roleHoldersGive('three', 1);

    $queries = 0;
    $table = Tables::name('role_user');

    DB::listen(function ($query) use (&$queries, $table) {
        if (str_contains($query->sql, $table) && str_contains($query->sql, 'count(')) {
            $queries++;
        }
    });

    app(ListRolesAction::class)($admin);

    expect($queries)->toBe(1);
});

it('serialises the holders after the abilities in the list and in the single role', function () {
    /** @var TestCase $this */
    $admin = roleHoldersAdmin();
    roleHoldersGive('editor', 2);

    $list = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles'))->assertOk();
    $one = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles/editor'))->assertOk();

    expect(array_keys($list->json('0')))->toBe(['slug', 'name', 'description', 'owner', 'tier', 'domain', 'abilities', 'holders'])
        ->and($one->json('holders'))->toBe(2)
        ->and(array_column($list->json(), 'holders', 'slug')['editor'])->toBe(2);
});

it('is built with the count of the holders', function () {
    $data = new RoleData(slug: 'a', name: 'A', description: null, owner: false, tier: 'ordinary', domain: null, abilities: [], holders: 4);

    expect($data->holders)->toBe(4);
});
