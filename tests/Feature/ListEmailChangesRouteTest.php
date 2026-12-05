<?php

declare(strict_types=1);

use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function listChangesRouteAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function listChangesRouteRow(HostUser $user, string $old, string $new): void
{
    PendingEmailChange::query()->create([
        'user_id' => $user->getKey(),
        'new_email' => $new,
        'old_email' => $old,
        'requested_at' => '2026-11-01 09:00:00',
        'confirmed_at' => '2026-11-01 09:00:00',
        'apply_after' => '2026-11-01 09:00:00',
        'applied_at' => '2026-11-01 09:00:00',
    ]);
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $target = HostUser::factory()->create();

    $this->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email-changes"))->assertUnauthorized();
});

it('answers 403 to a user who is not the administrator', function () {
    /** @var TestCase $this */
    listChangesRouteAdmin();
    $user = HostUser::factory()->create();
    $target = HostUser::factory()->create();
    listChangesRouteRow($target, 'a@example.com', 'b@example.com');

    $this->actingAs($user)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email-changes"))->assertForbidden();
});

it('answers 200 with the history without asking for a password confirmation', function () {
    /** @var TestCase $this */
    $admin = listChangesRouteAdmin();
    $target = HostUser::factory()->create();
    listChangesRouteRow($target, 'a@example.com', 'b@example.com');

    $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email-changes"))
        ->assertOk()
        ->assertExactJson([
            ['old_email' => 'a@example.com', 'new_email' => 'b@example.com', 'changed_at' => '2026-11-01T09:00:00+00:00'],
        ]);
});

it('answers 200 with an empty list for a user without history', function () {
    /** @var TestCase $this */
    $admin = listChangesRouteAdmin();
    $target = HostUser::factory()->create();

    $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email-changes"))
        ->assertOk()
        ->assertExactJson([]);
});

it('answers 404 for an unknown user', function () {
    /** @var TestCase $this */
    $admin = listChangesRouteAdmin();

    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users/999999/email-changes'))->assertNotFound();
});

it('throttles the route to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = listChangesRouteAdmin();
    $target = HostUser::factory()->create();
    config()->set('identity.rate_limits.admin', ['attempts' => 2, 'decay_seconds' => 600]);

    $statuses = [];

    foreach ([1, 2, 3] as $attempt) {
        $statuses[] = $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email-changes"))->getStatusCode();
    }

    expect($statuses)->toBe([200, 200, 429]);
});
