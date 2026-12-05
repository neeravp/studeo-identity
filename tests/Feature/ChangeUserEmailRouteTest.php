<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function changeEmailRouteAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function changeEmailRouteTarget(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'old-'.uniqid().'@example.com']);

    return $user;
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $target = changeEmailRouteTarget();

    $this->putJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email"), ['email' => 'new@example.com'])->assertUnauthorized();
});

it('answers 403 to a user who is not the administrator and changes nothing', function () {
    /** @var TestCase $this */
    changeEmailRouteAdmin();
    $user = changeEmailRouteTarget();
    $target = changeEmailRouteTarget();
    $before = $target->email;

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email"), ['email' => 'new@example.com'])
        ->assertForbidden();

    expect(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe($before);
});

it('answers 423 without a recent password confirmation and changes nothing', function () {
    /** @var TestCase $this */
    $admin = changeEmailRouteAdmin();
    $target = changeEmailRouteTarget();
    $before = $target->email;

    $this->actingAs($admin)
        ->putJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email"), ['email' => 'new@example.com'])
        ->assertStatus(423);

    expect(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe($before);
});

it('answers 204 and changes the address of the target', function () {
    /** @var TestCase $this */
    Notification::fake();
    $admin = changeEmailRouteAdmin();
    $target = changeEmailRouteTarget();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email"), ['email' => 'new@example.com'])
        ->assertNoContent();

    expect(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe('new@example.com');
});

it('answers 422 under email for a missing, taken or unchanged address', function (?string $address) {
    /** @var TestCase $this */
    $admin = changeEmailRouteAdmin();
    $target = changeEmailRouteTarget();
    $payload = $address === null ? [] : ['email' => $address === 'same' ? $target->email : $address];
    HostUser::factory()->create(['email' => 'taken@example.com']);

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email"), $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');
})->with([
    'missing' => [null],
    'taken' => ['taken@example.com'],
    'unchanged' => ['same'],
]);

it('answers 404 for an unknown user', function () {
    /** @var TestCase $this */
    $admin = changeEmailRouteAdmin();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/users/999999/email'), ['email' => 'new@example.com'])
        ->assertNotFound();
});

it('throttles the route to the configured sensitive limit', function () {
    /** @var TestCase $this */
    Notification::fake();
    $admin = changeEmailRouteAdmin();
    config()->set('identity.rate_limits.sensitive', ['attempts' => 2, 'decay_seconds' => 600]);

    $statuses = [];

    foreach (['a', 'b', 'c'] as $name) {
        $target = changeEmailRouteTarget();
        $statuses[] = $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->putJson(ApiPath::of("/identity/admin/users/{$target->getKey()}/email"), ['email' => "{$name}@example.com"])
            ->getStatusCode();
    }

    expect($statuses)->toBe([204, 204, 429]);
});
