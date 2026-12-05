<?php

declare(strict_types=1);

use Studeo\Identity\Contracts\UserLookupContract;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function slugLookupCreateAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function slugLookupCreateEditorHolder(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor'])->users()->attach($user->getKey());

    return $user;
}

it('finds a role by a slug typed with capitals or spaces', function (string $typed) {
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    expect(Role::query()->forSlug($typed)->first()?->slug)->toBe('editor');
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
    'both' => [' EDITOR '],
]);

it('tells that a user holds a role named with capitals or spaces when the roles are not loaded', function (string $typed) {
    $user = slugLookupCreateEditorHolder();

    expect($user->relationLoaded('roles'))->toBeFalse()
        ->and($user->hasRole('editor'))->toBeTrue()
        ->and($user->hasRole($typed))->toBeTrue();
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
]);

it('tells that a user holds a role named with capitals or spaces when the roles are loaded', function (string $typed) {
    $user = slugLookupCreateEditorHolder();
    $user->load('roles');

    expect($user->relationLoaded('roles'))->toBeTrue()
        ->and($user->hasRole('editor'))->toBeTrue()
        ->and($user->hasRole($typed))->toBeTrue();
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
]);

it('tells through the lookup contract that a user holds a role named with capitals or spaces', function (string $typed) {
    $user = slugLookupCreateEditorHolder();
    $lookup = app(UserLookupContract::class);

    expect($lookup->hasRole($user->getKey(), 'editor'))->toBeTrue()
        ->and($lookup->hasRole($user->getKey(), $typed))->toBeTrue();
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
]);

it('shows a role whose slug is typed with capitals in the route', function () {
    /** @var TestCase $this */
    $admin = slugLookupCreateAdmin();
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/roles/Editor'));

    $response->assertOk();
    expect($response->json('slug'))->toBe('editor');
});
