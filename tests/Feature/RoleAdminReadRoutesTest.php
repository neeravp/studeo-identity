<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Actions\ListAbilitiesAction;
use Studeo\Identity\Actions\ListRolesAction;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
    app(AbilityRegistry::class)->register(['forum.topics.pin', 'forum.topics.move', 'blog.posts.publish']);
});

function createRoleReader(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    return $user;
}

function createReadOutsider(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

it('lists the roles ordered by slug with their name, description, abilities and owner flag', function () {
    /** @var TestCase $this */
    $reader = createRoleReader();

    Role::firstOrCreate(['slug' => 'zeta'], ['name' => 'Zeta', 'description' => 'Zeta role']);
    $alpha = Role::firstOrCreate(['slug' => 'alpha'], ['name' => 'Alpha', 'description' => 'Alpha role']);
    Role::firstOrCreate(['slug' => 'beta'], ['name' => 'Beta', 'description' => null]);

    RoleAbility::create(['role_id' => $alpha->id, 'ability' => 'forum.topics.pin']);

    $response = $this->actingAs($reader)->getJson(ApiPath::of('/identity/admin/roles'));

    $response->assertOk();
    $data = $response->json();
    expect($data)->toBeArray()
        ->and(count($data))->toBeGreaterThanOrEqual(4);

    $item = $data[0];
    expect(array_keys($item))->toBe(['slug', 'name', 'description', 'owner', 'tier', 'domain', 'abilities', 'holders']);

    $slugs = array_column($data, 'slug');
    $sortedSlugs = $slugs;
    sort($sortedSlugs);
    expect($slugs)->toBe($sortedSlugs);

    $alphaMatches = array_values(array_filter(
        $data,
        fn (mixed $entry): bool => is_array($entry) && ($entry['slug'] ?? null) === 'alpha'
    ));
    $alphaData = $alphaMatches[0] ?? null;
    expect($alphaData)->not->toBeNull()
        ->and($alphaData['name'])->toBe('Alpha')
        ->and($alphaData['description'])->toBe('Alpha role')
        ->and($alphaData['owner'])->toBeFalse()
        ->and($alphaData['abilities'])->toBe(['forum.topics.pin']);
});

it('flags the owner role as the owner and no other role', function () {
    /** @var TestCase $this */
    $admin = createRoleReader('admin');
    Role::firstOrCreate(['slug' => 'owner'], ['name' => 'Owner']);
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles'));
    $response->assertOk();
    /** @var array<string, array<string, mixed>> $roles */
    $roles = array_column($response->json(), null, 'slug');

    expect($roles['admin']['owner'])->toBeTrue()
        ->and($roles['owner']['owner'])->toBeFalse()
        ->and($roles['editor']['owner'])->toBeFalse();
});

it('lists the abilities mapped to a role in sorted order', function () {
    /** @var TestCase $this */
    $admin = createRoleReader();
    $role = Role::firstOrCreate(['slug' => 'moderator'], ['name' => 'Moderator']);

    RoleAbility::create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);
    RoleAbility::create(['role_id' => $role->id, 'ability' => 'forum.topics.move']);
    RoleAbility::create(['role_id' => $role->id, 'ability' => 'blog.posts.publish']);

    $response = $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/roles/{$role->slug}"));
    $response->assertOk();

    expect($response->json('abilities'))->toBe([
        'blog.posts.publish',
        'forum.topics.move',
        'forum.topics.pin',
    ]);
});

it('shows one role by its slug', function () {
    /** @var TestCase $this */
    $admin = createRoleReader();
    $role = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor', 'description' => 'Editor description']);
    RoleAbility::create(['role_id' => $role->id, 'ability' => 'blog.posts.publish']);

    $response = $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/roles/{$role->slug}"));
    $response->assertOk();

    expect($response->json())->toBe([
        'slug' => 'editor',
        'name' => 'Editor',
        'description' => 'Editor description',
        'owner' => false,
        'tier' => 'ordinary',
        'domain' => null,
        'abilities' => ['blog.posts.publish'],
        'holders' => 0,
    ]);
});

it('shows the administrator role flagged as the owner', function () {
    /** @var TestCase $this */
    $admin = createRoleReader('admin');

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles/admin'));
    $response->assertOk();

    expect($response->json('slug'))->toBe('admin')
        ->and($response->json('owner'))->toBeTrue();
});

it('answers 404 for a role that does not exist', function (string $slug) {
    /** @var TestCase $this */
    $admin = createRoleReader();

    $response = $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/roles/{$slug}"));

    $response->assertNotFound();
})->with([
    'unknown' => 'ghost',
    'with a space' => rawurlencode('a b'),
    'too long' => str_repeat('a', 300),
]);

it('lists the abilities of the catalogue in sorted order', function () {
    /** @var TestCase $this */
    $admin = createRoleReader();

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/abilities'));
    $response->assertOk();

    expect($response->json())->toBe([
        'blog.posts.publish',
        'forum.topics.move',
        'forum.topics.pin',
    ]);
});

it('lists no abilities when none is registered', function () {
    /** @var TestCase $this */
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();

    $admin = createRoleReader();

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/abilities'));
    $response->assertOk();

    expect($response->json())->toBe([]);
});

it('denies the reading routes with a 403 status code to a user without the administrator role', function (string $method, string $uri) {
    /** @var TestCase $this */
    createRoleReader();
    $outsider = createReadOutsider();

    $response = $this->actingAs($outsider)->json($method, $uri);

    $response->assertForbidden();
})->with([
    'roles index' => ['GET', ApiPath::of('/identity/admin/roles')],
    'roles show' => ['GET', ApiPath::of('/identity/admin/roles/admin')],
    'abilities index' => ['GET', ApiPath::of('/identity/admin/abilities')],
]);

it('rejects the reading routes from a guest with a 401 status code', function (string $method, string $uri) {
    /** @var TestCase $this */
    $response = $this->json($method, $uri);

    $response->assertUnauthorized();
})->with([
    'roles index' => ['GET', ApiPath::of('/identity/admin/roles')],
    'roles show' => ['GET', ApiPath::of('/identity/admin/roles/admin')],
    'abilities index' => ['GET', ApiPath::of('/identity/admin/abilities')],
]);

it('does not ask for recent confirmation to read roles and abilities', function () {
    /** @var TestCase $this */
    $admin = createRoleReader();

    $this->actingAs($admin)
        ->withSession([])
        ->getJson(ApiPath::of('/identity/admin/roles'))
        ->assertOk();

    $this->actingAs($admin)
        ->withSession([])
        ->getJson(ApiPath::of('/identity/admin/roles/admin'))
        ->assertOk();

    $this->actingAs($admin)
        ->withSession([])
        ->getJson(ApiPath::of('/identity/admin/abilities'))
        ->assertOk();
});

it('throttles the reading routes to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = createRoleReader();

    config()->set('identity.rate_limits.admin', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles'))->assertOk();
    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles'))->assertOk();
    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles'))->assertStatus(429);
});

it('applies the administrator middleware and the admin limiter to the three routes in that order and no confirmation middleware', function (string $routeName) {
    $routes = Route::getRoutes();
    $route = $routes->getByName($routeName) ?? throw new RuntimeException("Route [{$routeName}] missing.");
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $expectedConfirm = app(ApiRoutes::class)->confirmation();
    $adminLimiterName = (string) config('identity.limiters.admin');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey('identity.admin')
        ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
        ->and($positions['identity.admin'])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
        ->and($positions)->not->toHaveKey($expectedConfirm)
        ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();
})->with([
    'roles index' => 'identity.admin.roles.index',
    'roles show' => 'identity.admin.roles.show',
    'abilities index' => 'identity.admin.abilities.index',
]);

it('refuses the reading actions for a user without the administrator role', function (string $actionClass) {
    $outsider = createReadOutsider();
    $role = new Role(['slug' => 'editor', 'name' => 'Editor']);

    $action = app($actionClass);

    expect(function () use ($action, $outsider, $role) {
        if ($action instanceof ShowRoleAction) {
            $action($outsider, $role);
        } else {
            $action($outsider);
        }
    })->toThrow(AuthorizationException::class);
})->with([
    'ListRolesAction' => ListRolesAction::class,
    'ShowRoleAction' => ShowRoleAction::class,
    'ListAbilitiesAction' => ListAbilitiesAction::class,
]);

it('reads the roles with a fixed number of queries on the role ability table', function () {
    /** @var TestCase $this */
    $admin = createRoleReader();

    $role1 = Role::firstOrCreate(['slug' => 'role-one'], ['name' => 'Role One']);
    $role2 = Role::firstOrCreate(['slug' => 'role-two'], ['name' => 'Role Two']);
    $role3 = Role::firstOrCreate(['slug' => 'role-three'], ['name' => 'Role Three']);

    RoleAbility::create(['role_id' => $role1->id, 'ability' => 'forum.topics.pin']);
    RoleAbility::create(['role_id' => $role2->id, 'ability' => 'forum.topics.move']);
    RoleAbility::create(['role_id' => $role3->id, 'ability' => 'blog.posts.publish']);

    $abilityQueries = 0;
    $tableName = Tables::name('role_ability');

    DB::listen(function ($query) use (&$abilityQueries, $tableName) {
        if (str_contains($query->sql, $tableName) || str_contains($query->sql, 'role_ability')) {
            $abilityQueries++;
        }
    });

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles'));
    $response->assertOk();

    expect($abilityQueries)->toBe(1);
});

it('sorts the abilities of a role in the application and not by the order the database returns them', function () {
    $admin = createRoleReader();
    $role = new Role(['slug' => 'moderator', 'name' => 'Moderator']);
    $role->setRelation('abilities', collect([
        new RoleAbility(['ability' => 'forum.topics.pin']),
        new RoleAbility(['ability' => 'forum.topics.move']),
        new RoleAbility(['ability' => 'blog.posts.publish']),
    ]));

    $action = app(ShowRoleAction::class);
    $data = $action($admin, $role);

    expect($data->abilities)->toBe([
        'blog.posts.publish',
        'forum.topics.move',
        'forum.topics.pin',
    ]);
});
