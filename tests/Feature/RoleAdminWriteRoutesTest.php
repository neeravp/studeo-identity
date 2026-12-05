<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('identity.default_role', null);
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
    app(AbilityRegistry::class)->register(['forum.topics.pin', 'forum.topics.move', 'blog.posts.publish']);
});

function createRoleWriter(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    return $user;
}

function createWriteOutsider(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

it('creates a role and answers 201 with the role data', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [
            'name' => 'Editor',
            'slug' => 'editor',
            'description' => 'Editor description',
        ]);

    $response->assertStatus(201);
    expect($response->json())->toBe([
        'slug' => 'editor',
        'name' => 'Editor',
        'description' => 'Editor description',
        'owner' => false,
        'tier' => 'ordinary',
        'domain' => null,
        'abilities' => [],
        'holders' => 0,
    ]);

    expect(Role::query()->where('slug', 'editor')->exists())->toBeTrue();
});

it('lower-cases the slug when creating a role and answers with the stored slug', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [
            'name' => 'Reviewer',
            'slug' => '  REVIEWER  ',
            'description' => null,
        ]);

    $response->assertStatus(201);
    expect($response->json('slug'))->toBe('reviewer');
    expect(Role::query()->where('slug', 'reviewer')->exists())->toBeTrue();
});

it('answers 422 on the slug when the slug of a new role is reserved', function (string $slug) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [
            'name' => 'Reserved Role',
            'slug' => $slug,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);
    expect($response->json('errors.slug.0'))->toBe('The slug is reserved.');

    $expectedCount = $slug === 'admin' ? 1 : 0;
    expect(Role::query()->where('slug', $slug)->count())->toBe($expectedCount);
})->with([
    'administrator role' => ['admin'],
]);

it('answers 422 on the slug when the slug of a new role is invalid', function (string $slug) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [
            'name' => 'Invalid Slug Role',
            'slug' => $slug,
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);
})->with([
    'space' => 'has space',
    'one character' => 'a',
]);

it('answers 422 on the slug when the slug of a new role already exists', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Existing', 'slug' => 'existing']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [
            'name' => 'Existing Role',
            'slug' => 'existing',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);
});

it('answers 422 when a field of a new role is missing or has the wrong type', function (array $payload) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), $payload);

    $response->assertStatus(422);
})->with([
    'no name' => [['slug' => 'valid-slug']],
    'no slug' => [['name' => 'Valid Name']],
    'name array' => [['name' => ['invalid'], 'slug' => 'valid-slug']],
    'slug array' => [['name' => 'Valid Name', 'slug' => ['invalid']]],
    'description array' => [['name' => 'Valid Name', 'slug' => 'valid-slug', 'description' => ['invalid']]],
]);

it('changes the name and description of a role, leaves its slug and ignores a slug in the body, and answers 200 with the role data', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    $role = Role::create(['name' => 'Manager', 'slug' => 'manager', 'description' => 'Old desc']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->patchJson(ApiPath::of('/identity/admin/roles/manager'), [
            'name' => 'General Manager',
            'description' => 'New desc',
            'slug' => 'ignored-slug',
        ]);

    $response->assertOk();
    expect($response->json())->toBe([
        'slug' => 'manager',
        'name' => 'General Manager',
        'description' => 'New desc',
        'owner' => false,
        'tier' => 'ordinary',
        'domain' => null,
        'abilities' => [],
        'holders' => 0,
    ]);

    $role->refresh();
    expect($role->slug)->toBe('manager')
        ->and($role->name)->toBe('General Manager')
        ->and($role->description)->toBe('New desc');
    expect(Role::query()->where('slug', 'ignored-slug')->exists())->toBeFalse();
});

it('answers 403 when the role to change is the owner role', function (string $slug) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->patchJson(ApiPath::of("/identity/admin/roles/{$slug}"), [
            'name' => 'Hacked Name',
        ]);

    $response->assertForbidden();
})->with([
    'administrator role' => ['admin'],
]);

it('answers 404 when the role to change does not exist', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->patchJson(ApiPath::of('/identity/admin/roles/nonexistent'), [
            'name' => 'New Name',
        ]);

    $response->assertNotFound();
});

it('answers 422 when the name or description of a change is empty or has the wrong type', function (array $payload) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Moderator', 'slug' => 'moderator']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->patchJson(ApiPath::of('/identity/admin/roles/moderator'), $payload);

    $response->assertStatus(422);
})->with([
    'empty name' => [['name' => '']],
    'name array' => [['name' => ['invalid']]],
    'description array' => [['name' => 'Valid Name', 'description' => ['invalid']]],
]);

it('deletes a role that nobody holds and answers 204', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Throwaway', 'slug' => 'throwaway']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/throwaway'));

    $response->assertNoContent();
    expect($response->getContent())->toBe('');
    expect(Role::query()->where('slug', 'throwaway')->exists())->toBeFalse();
});

it('answers 404 when the role to delete is deleted after the lookup and before the action locks it', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Throwaway', 'slug' => 'throwaway']);

    $armed = true;
    DB::beforeExecuting(function (string $query) use (&$armed): void {
        if ($armed && str_contains($query, 'for update')) {
            $armed = false;
            Role::query()->where('slug', 'throwaway')->delete();
        }
    });

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/throwaway'))
        ->assertNotFound();
});

it('answers 422 on the role when the role to delete is held by a user and keeps the role', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    $held = Role::create(['name' => 'Held Role', 'slug' => 'held']);
    $user = HostUser::factory()->create();
    $held->users()->attach($user->getKey());

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/held'));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['role']);
    expect(Role::query()->where('slug', 'held')->exists())->toBeTrue();
});

it('answers 422 on the role when the role to delete is the default role', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Default Role', 'slug' => 'default-role']);
    config()->set('identity.default_role', 'default-role');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/default-role'));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['role']);
    expect(Role::query()->where('slug', 'default-role')->exists())->toBeTrue();
});

it('answers 403 when the role to delete is the owner role', function (string $slug) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of("/identity/admin/roles/{$slug}"));

    $response->assertForbidden();
    expect(Role::query()->where('slug', $slug)->exists())->toBeTrue();
})->with([
    'administrator role' => ['admin'],
]);

it('answers 404 when the role to delete does not exist', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/missing-role'));

    $response->assertNotFound();
});

it('sets the abilities of a role and answers 200 with the role data that lists them', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Curator', 'slug' => 'curator']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/curator/abilities'), [
            'abilities' => ['forum.topics.pin', 'blog.posts.publish'],
        ]);

    $response->assertOk();
    $data = $response->json();
    expect($data['slug'])->toBe('curator')
        ->and($data['abilities'])->toBe(['blog.posts.publish', 'forum.topics.pin']);
});

it('answers 422 on the abilities when an ability is not in the catalogue', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Curator', 'slug' => 'curator']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/curator/abilities'), [
            'abilities' => ['unknown.ability'],
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['abilities']);
    expect($response->json('errors.abilities.0'))->toBe(
        'The ability [unknown.ability] is not in the ability catalogue and cannot be mapped to a role.'
    );
});

it('answers 422 on the abilities when an ability is reserved by Identity', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Curator', 'slug' => 'curator']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/curator/abilities'), [
            'abilities' => ['identity.manage-roles'],
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['abilities']);
    expect($response->json('errors.abilities.0'))->toBe(
        'The ability [identity.manage-roles] is reserved by Identity and cannot be mapped to a role.'
    );
});

it('answers 403 when the role to set abilities for is the owner role', function (string $slug) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of("/identity/admin/roles/{$slug}/abilities"), [
            'abilities' => ['forum.topics.pin'],
        ]);

    $response->assertForbidden();
})->with([
    'administrator role' => ['admin'],
]);

it('answers 404 when the role to set abilities for does not exist', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/missing-role/abilities'), [
            'abilities' => ['forum.topics.pin'],
        ]);

    $response->assertNotFound();
});

it('answers 422 when the abilities are missing or are not a list of strings', function (array $payload) {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    Role::create(['name' => 'Curator', 'slug' => 'curator']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/curator/abilities'), $payload);

    $response->assertStatus(422);
})->with([
    'absent' => [[]],
    'string' => [['abilities' => 'forum.topics.pin']],
    'list with an array' => [['abilities' => [['nested']]]],
]);

it('removes all abilities of a role when an empty list is sent', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');
    $role = Role::create(['name' => 'Curator', 'slug' => 'curator']);
    RoleAbility::create(['role_id' => $role->id, 'ability' => 'forum.topics.pin']);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/curator/abilities'), [
            'abilities' => [],
        ]);

    $response->assertOk();
    expect($response->json('abilities'))->toBe([]);
    expect(RoleAbility::query()->where('role_id', $role->id)->count())->toBe(0);
});

it('denies the write routes with a 403 status code to a user without the administrator role', function (string $method, string $path, array $payload) {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'target-role'], ['name' => 'Target Role']);
    createRoleWriter('admin');

    $outsider = createWriteOutsider();

    $response = $this->actingAs($outsider)
        ->json($method, $path, $payload);

    $response->assertForbidden();
    expect(Role::query()->where('slug', 'denied-role')->exists())->toBeFalse();
    $target = Role::query()->where('slug', 'target-role')->first();
    expect($target)->not->toBeNull()
        ->and($target?->name)->toBe('Target Role');
})->with([
    'store' => ['POST', ApiPath::of('/identity/admin/roles'), ['name' => 'Denied Role', 'slug' => 'denied-role']],
    'update' => ['PATCH', ApiPath::of('/identity/admin/roles/target-role'), ['name' => 'Updated Name']],
    'destroy' => ['DELETE', ApiPath::of('/identity/admin/roles/target-role'), []],
    'sync' => ['PUT', ApiPath::of('/identity/admin/roles/target-role/abilities'), ['abilities' => []]],
]);

it('rejects the write routes from a guest with a 401 status code', function (string $method, string $path, array $payload) {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'target-role'], ['name' => 'Target Role']);

    $response = $this->json($method, $path, $payload);

    $response->assertUnauthorized();
})->with([
    'store' => ['POST', ApiPath::of('/identity/admin/roles'), ['name' => 'Guest Role', 'slug' => 'guest-role']],
    'update' => ['PATCH', ApiPath::of('/identity/admin/roles/target-role'), ['name' => 'Updated Name']],
    'destroy' => ['DELETE', ApiPath::of('/identity/admin/roles/target-role'), []],
    'sync' => ['PUT', ApiPath::of('/identity/admin/roles/target-role/abilities'), ['abilities' => []]],
]);

it('requires recent confirmation for the write routes', function (string $method, string $path, array $payload, string $confirmationState) {
    /** @var TestCase $this */
    Role::firstOrCreate(['slug' => 'unconfirmed-target'], ['name' => 'Target']);
    $admin = createRoleWriter('admin');
    $timeout = (int) config('identity.confirmation_timeout', 900);

    $session = match ($confirmationState) {
        'absent' => [],
        'expired' => ['auth.password_confirmed_at' => time() - ($timeout + 60)],
        default => [],
    };

    $response = $this->actingAs($admin)
        ->withSession($session)
        ->json($method, $path, $payload);

    $response->assertStatus(423);
    expect(Role::query()->where('slug', 'unconfirmed-role')->exists())->toBeFalse();
    $target = Role::query()->where('slug', 'unconfirmed-target')->first();
    expect($target)->not->toBeNull()
        ->and($target?->name)->toBe('Target');
})->with([
    'store' => ['POST', ApiPath::of('/identity/admin/roles'), ['name' => 'Unconfirmed Role', 'slug' => 'unconfirmed-role']],
    'update' => ['PATCH', ApiPath::of('/identity/admin/roles/unconfirmed-target'), ['name' => 'Updated Name']],
    'destroy' => ['DELETE', ApiPath::of('/identity/admin/roles/unconfirmed-target'), []],
    'sync' => ['PUT', ApiPath::of('/identity/admin/roles/unconfirmed-target/abilities'), ['abilities' => []]],
])->with([
    'absent' => 'absent',
    'expired' => 'expired',
]);

it('throttles the write routes to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = createRoleWriter('admin');

    config()->set('identity.rate_limits.admin', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [])
        ->assertStatus(422);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [])
        ->assertStatus(422);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), [])
        ->assertStatus(429);
});

it('applies the administrator middleware, confirmation and admin limiter to the four routes in that order', function (string $routeName) {
    $routes = Route::getRoutes();
    $route = $routes->getByName($routeName) ?? throw new RuntimeException("Route [{$routeName}] missing.");
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $expectedConfirm = app(ApiRoutes::class)->confirmation();
    $adminLimiterName = (string) config('identity.limiters.admin');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey('identity.admin')
        ->and($positions)->toHaveKey($expectedConfirm)
        ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
        ->and($positions['identity.admin'])->toBeLessThan($positions[$expectedConfirm])
        ->and($positions[$expectedConfirm])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
        ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();
})->with([
    'store' => 'identity.admin.roles.store',
    'update' => 'identity.admin.roles.update',
    'destroy' => 'identity.admin.roles.destroy',
    'sync' => 'identity.admin.roles.abilities.sync',
]);
