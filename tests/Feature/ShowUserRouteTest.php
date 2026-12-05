<?php

declare(strict_types=1);

use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function showUserRouteAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $target = HostUser::factory()->create();

    $this->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}"))->assertUnauthorized();
});

it('answers 403 to a user who is not the administrator', function () {
    /** @var TestCase $this */
    showUserRouteAdmin();
    $user = HostUser::factory()->create();
    $target = HostUser::factory()->create();

    $this->actingAs($user)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}"))->assertForbidden();
});

it('answers 200 with the user, the roles and the open actions without asking for a password confirmation', function () {
    /** @var TestCase $this */
    $admin = showUserRouteAdmin();
    $target = HostUser::factory()->create(['name' => 'Beatrice', 'email' => 'bea@example.com']);
    UserProfile::factory()->create(['user_id' => $target->getKey(), 'username' => 'bea']);

    $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}"))
        ->assertOk()
        ->assertJsonPath('data.id', (string) $target->getKey())
        ->assertJsonPath('data.name', 'Beatrice')
        ->assertJsonPath('data.username', 'bea')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.can.suspend', true);
});

it('answers 404 for an unknown user', function () {
    /** @var TestCase $this */
    $admin = showUserRouteAdmin();

    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users/999999'))->assertNotFound();
});

it('throttles the route to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = showUserRouteAdmin();
    $target = HostUser::factory()->create();
    config()->set('identity.rate_limits.admin', ['attempts' => 2, 'decay_seconds' => 600]);

    $statuses = [];

    foreach ([1, 2, 3] as $attempt) {
        $statuses[] = $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}"))->getStatusCode();
    }

    expect($statuses)->toBe([200, 200, 429]);
});
