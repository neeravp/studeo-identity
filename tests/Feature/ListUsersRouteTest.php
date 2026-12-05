<?php

declare(strict_types=1);

use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\UserListLimits;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function listUsersRouteAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create(['name' => 'Zed Admin']);
    $role->users()->attach($admin->getKey());

    return $admin;
}

/**
 * @param  list<string>  $names
 */
function listUsersRouteMembers(array $names): void
{
    foreach ($names as $name) {
        HostUser::factory()->create(['name' => $name]);
    }
}

/**
 * @return array<int|string, array<mixed>|string>
 */
function listUsersRouteQuery(?string $url): array
{
    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    return $query;
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->getJson(ApiPath::of('/identity/admin/users'))->assertUnauthorized();
});

it('answers 403 to a user who is not the administrator', function () {
    /** @var TestCase $this */
    listUsersRouteAdmin();
    $user = HostUser::factory()->create();

    $this->actingAs($user)->getJson(ApiPath::of('/identity/admin/users'))->assertForbidden();
});

it('answers 200 with the rows, the paging and the links without asking for a password confirmation', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users'));

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [['id', 'name', 'username', 'email', 'email_verified', 'roles', 'status', 'invitation_status', 'created_at', 'can' => ['suspend', 'reinstate', 'delete', 'change_email']]],
            'meta' => ['current_page', 'per_page', 'total', 'last_page', 'sort'],
            'links' => ['first', 'last', 'prev', 'next'],
        ])
        ->assertJsonPath('data.0.name', 'Zed Admin')
        ->assertJsonPath('meta.sort', 'name');
});

it('answers the page asked for with the paging of the whole list', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();
    listUsersRouteMembers(['Abe', 'Bea', 'Cara', 'Dan']);

    $response = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users?page=2&per_page=2'));

    $response->assertOk()
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.total', 5)
        ->assertJsonPath('meta.last_page', 3)
        ->assertJsonPath('data.0.name', 'Cara')
        ->assertJsonPath('data.1.name', 'Dan');
});

it('keeps the filters and the order in the links of the page', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();
    listUsersRouteMembers(['Abe', 'Bea', 'Cara']);

    $answer = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users?page=2&per_page=1&sort=-name&status=active'))->assertOk();
    $links = $answer->json('links');

    expect($answer->json('meta.sort'))->toBe('-name')
        ->and(listUsersRouteQuery($links['next']))->toEqual(['per_page' => '1', 'sort' => '-name', 'status' => 'active', 'page' => '3'])
        ->and(listUsersRouteQuery($links['prev']))->toEqual(['per_page' => '1', 'sort' => '-name', 'status' => 'active', 'page' => '1'])
        ->and(listUsersRouteQuery($links['first'])['page'])->toBe('1')
        ->and(listUsersRouteQuery($links['last'])['page'])->toBe('4')
        ->and(str_starts_with((string) $links['next'], route('identity.admin.users.index')))->toBeTrue();
});

it('answers null for the previous and the next link when the list has one page', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $links = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users'))->assertOk()->json('links');

    expect($links['prev'])->toBeNull()
        ->and($links['next'])->toBeNull()
        ->and($links['first'])->toBe($links['last']);
});

it('reads an empty value of a parameter as absent', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users?status=&q=&role='))->assertOk()->assertJsonPath('meta.total', 1);
});

it('refuses a parameter the list does not have, under its own name', function (string $name) {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users?{$name}=1"))->assertUnprocessable()->assertJsonValidationErrors([$name]);
})->with(['foo', 'id', 'user_id', 'table', 'filter']);

it('refuses a value the list does not accept with 422 under the parameter', function (string $query, string $field) {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $this->actingAs($admin)->getJson(ApiPath::of("/identity/admin/users?{$query}"))->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'a page that is not a number' => ['page=abc', 'page'],
    'a page above the largest' => ['page=1000001', 'page'],
    'a page near the largest integer' => ['page='.PHP_INT_MAX.'&per_page=100', 'page'],
    'a page size above the largest' => ['per_page=101', 'per_page'],
    'a column that is not offered' => ['sort=password', 'sort'],
    'a status that does not exist' => ['status=banned', 'status'],
    'an invitation state that does not exist' => ['invitation=sent', 'invitation'],
    'a role that does not exist' => ['role=ghost', 'role'],
    'a search text that is too short' => ['q=a', 'q'],
]);

it('answers the largest page with an empty list', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users?page='.UserListLimits::MAXIMUM_PAGE.'&per_page=100'))
        ->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.current_page', UserListLimits::MAXIMUM_PAGE);
});

it('answers a refused value with 422 and the errors as JSON when JSON is not asked for', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();

    $this->actingAs($admin)->call('GET', ApiPath::of('/identity/admin/users'), ['page' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['page']);
});

it('throttles the route to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = listUsersRouteAdmin();
    config()->set('identity.rate_limits.admin', ['attempts' => 2, 'decay_seconds' => 600]);

    $statuses = [];

    foreach ([1, 2, 3] as $attempt) {
        $statuses[] = $this->actingAs($admin)->getJson(ApiPath::of('/identity/admin/users'))->getStatusCode();
    }

    expect($statuses)->toBe([200, 200, 429]);
});
