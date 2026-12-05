<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Http\Middleware\EnsureUserHasRole;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

it('permits access through the role middleware when the user has the required role slug', function () {
    /** @var TestCase $this */
    Route::middleware('role:editor')->get('/test-role-permitted', fn () => response()->json(['status' => 'ok']));

    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    $response = $this->actingAs($user)->getJson('/test-role-permitted');

    $response->assertOk()
        ->assertJson(['status' => 'ok']);
});

it('denies access with a 403 response through the role middleware when the user lacks the role', function () {
    /** @var TestCase $this */
    Route::middleware('role:editor')->get('/test-role-denied', fn () => response()->json(['status' => 'ok']));

    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $holder = HostUser::factory()->create();
    $role->users()->attach($holder->getKey());

    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)->getJson('/test-role-denied');

    $response->assertForbidden();
});

it('permits access when the user holds any one of several listed role slugs', function () {
    /** @var TestCase $this */
    Route::middleware('role:author,editor')->get('/test-role-multiple-permitted', fn () => response()->json(['status' => 'ok']));

    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    $response = $this->actingAs($user)->getJson('/test-role-multiple-permitted');

    $response->assertOk()
        ->assertJson(['status' => 'ok']);
});

it('denies access with a 403 response when the user holds none of several listed role slugs', function () {
    /** @var TestCase $this */
    Route::middleware('role:author,editor')->get('/test-role-multiple-denied', fn () => response()->json(['status' => 'ok']));

    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $holder = HostUser::factory()->create();
    $role->users()->attach($holder->getKey());

    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)->getJson('/test-role-multiple-denied');

    $response->assertForbidden();
});

it('answers 401 through the role middleware to a guest', function () {
    /** @var TestCase $this */
    Route::middleware('role:editor')->get('/test-role-guest', fn () => response()->json(['status' => 'ok']));

    Role::create(['name' => 'Editor', 'slug' => 'editor']);

    $response = $this->getJson('/test-role-guest');

    $response->assertUnauthorized();
});

it('refuses a role middleware declared without a role slug', function (string $middleware) {
    /** @var TestCase $this */
    Route::middleware($middleware)->get('/test-role-invalid-declaration', fn () => response()->json(['status' => 'ok']));

    $user = HostUser::factory()->create();

    call_user_func([$this, 'withoutExceptionHandling']);

    expect(fn () => $this->actingAs($user)->getJson('/test-role-invalid-declaration'))
        ->toThrow(InvalidArgumentException::class, 'role:<slug>');
})->with([
    'no parameter' => 'role',
    'empty parameter' => 'role:',
]);

it('matches the role middleware by slug and not by name', function () {
    /** @var TestCase $this */
    Route::middleware('role:Editor')->get('/test-role-match-name', fn () => response()->json(['status' => 'ok']));
    Route::middleware('role:copy-editor')->get('/test-role-match-slug', fn () => response()->json(['status' => 'ok']));

    $role = Role::create(['name' => 'Editor', 'slug' => 'copy-editor']);
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    $this->actingAs($user)->getJson('/test-role-match-name')->assertForbidden();
    $this->actingAs($user)->getJson('/test-role-match-slug')->assertOk();
});

it('registers the role alias on the router', function () {
    /** @var Router $router */
    $router = app(Router::class);

    expect($router->getMiddleware())->toHaveKey('role')
        ->and($router->getMiddleware()['role'])->toBe(EnsureUserHasRole::class);
});
