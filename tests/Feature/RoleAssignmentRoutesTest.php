<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function assignmentRoutesOwner(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $owner */
    $owner = HostUser::factory()->create();
    $role->users()->attach($owner->getKey());

    return $owner;
}

function assignmentRoutesUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function assignmentRoutesRole(string $slug, string $name = '', ?string $description = null): Role
{
    return Role::firstOrCreate(
        ['slug' => $slug],
        ['name' => $name !== '' ? $name : ucfirst($slug), 'description' => $description]
    );
}

/**
 * @return array{'auth.password_confirmed_at': int}
 */
function assignmentRoutesConfirmedSession(): array
{
    return ['auth.password_confirmed_at' => time()];
}

/**
 * @param  array<string, mixed>|null  $session
 * @return TestResponse<Response>
 */
function assignmentRoutesSend(
    TestCase $test,
    string $action,
    ?HostUser $actor,
    string|int $userKey,
    string $roleSlug,
    ?array $session = null,
): TestResponse {
    $uri = ApiPath::of("/identity/users/{$userKey}/roles/{$roleSlug}");
    $client = $test;

    if ($actor !== null) {
        $client = $client->actingAs($actor);
    }

    if ($session !== null) {
        $client = $client->withSession($session);
    }

    return $action === 'assign' ? $client->putJson($uri) : $client->deleteJson($uri);
}

/**
 * @return TestResponse<Response>
 */
function assignmentRoutesSendIndex(TestCase $test, ?HostUser $actor): TestResponse
{
    $client = $test;

    if ($actor !== null) {
        $client = $client->actingAs($actor);
    }

    return $client->getJson(ApiPath::of('/identity/assignable-roles'));
}

it('answers 401 to a guest', function (string $routeType) {
    /** @var TestCase $this */
    $target = assignmentRoutesUser();
    assignmentRoutesRole('editor');

    $response = match ($routeType) {
        'assign', 'revoke' => assignmentRoutesSend($this, $routeType, null, $target->getKey(), 'editor'),
        'list' => assignmentRoutesSendIndex($this, null),
        default => throw new InvalidArgumentException("Unknown route type [{$routeType}]"),
    };

    $response->assertUnauthorized();
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
    'list' => 'list',
]);

it('requires recent confirmation and answers 423 without it', function (string $action, string $confirmationState) {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    $editor = assignmentRoutesRole('editor');
    $target = assignmentRoutesUser();
    if ($action === 'revoke') {
        $editor->users()->attach($target->getKey());
    }

    $timeout = (int) config('identity.confirmation_timeout', 900);
    $session = match ($confirmationState) {
        'expired' => ['auth.password_confirmed_at' => time() - ($timeout + 60)],
        default => [],
    };

    assignmentRoutesSend($this, $action, $owner, $target->getKey(), 'editor', session: $session)->assertStatus(423);

    expect($target->refresh()->hasRole('editor'))->toBe($action === 'revoke');
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
])->with([
    'absent' => 'absent',
    'expired' => 'expired',
]);

it('lets the owner assign a role and answers 204 with the actor on the event', function () {
    /** @var TestCase $this */
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);
    $owner = assignmentRoutesOwner();
    assignmentRoutesRole('editor');
    $target = assignmentRoutesUser();

    assignmentRoutesSend($this, 'assign', $owner, $target->getKey(), 'editor', session: assignmentRoutesConfirmedSession())->assertNoContent();

    expect($target->refresh()->hasRole('editor'))->toBeTrue();
    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->user->is($target)
        && $event->roleSlug === 'editor'
        && $event->actorId === $owner->getAuthIdentifier());
    Event::assertNotDispatched(UserRoleRevoked::class);
});

it('lets the owner revoke a role and answers 204 with the actor on the event', function () {
    /** @var TestCase $this */
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);
    $owner = assignmentRoutesOwner();
    $editor = assignmentRoutesRole('editor');
    $target = assignmentRoutesUser();
    $editor->users()->attach($target->getKey());

    assignmentRoutesSend($this, 'revoke', $owner, $target->getKey(), 'editor', session: assignmentRoutesConfirmedSession())->assertNoContent();

    expect($target->refresh()->hasRole('editor'))->toBeFalse();
    Event::assertDispatched(UserRoleRevoked::class, fn (UserRoleRevoked $event): bool => $event->user->is($target)
        && $event->roleSlug === 'editor'
        && $event->actorId === $owner->getAuthIdentifier());
    Event::assertNotDispatched(UserRoleAssigned::class);
});

it('lets the owner change the roles of themselves', function () {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    assignmentRoutesRole('editor');

    assignmentRoutesSend($this, 'assign', $owner, $owner->getKey(), 'editor', session: assignmentRoutesConfirmedSession())->assertNoContent();

    expect($owner->refresh()->hasRole('editor'))->toBeTrue();
});

it('answers the uniform 403 when the role is deleted after the checks and before the action locks it', function (string $action) {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    assignmentRoutesRole('editor');
    $target = assignmentRoutesUser();

    $armed = true;
    DB::beforeExecuting(function (string $query) use (&$armed): void {
        if ($armed && str_contains($query, 'for update')) {
            $armed = false;
            Role::query()->where('slug', 'editor')->delete();
        }
    });

    assignmentRoutesSend($this, $action, $owner, $target->getKey(), 'editor', session: assignmentRoutesConfirmedSession())->assertForbidden();
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
]);

it('answers 204 and dispatches no event when nothing changes', function (string $action) {
    /** @var TestCase $this */
    Event::fake([UserRoleAssigned::class, UserRoleRevoked::class]);
    $owner = assignmentRoutesOwner();
    $editor = assignmentRoutesRole('editor');
    $target = assignmentRoutesUser();

    if ($action === 'assign') {
        $editor->users()->attach($target->getKey());
    }

    assignmentRoutesSend($this, $action, $owner, $target->getKey(), 'editor', session: assignmentRoutesConfirmedSession())->assertNoContent();

    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(UserRoleRevoked::class);
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
]);

it('answers every refusal of the role with the same 403 and the same body, and changes nothing', function (string $action) {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    $member = assignmentRoutesUser();
    assignmentRoutesRole('manager')->users()->attach($member->getKey());
    $stranger = assignmentRoutesUser();
    assignmentRoutesRole('editor');
    $target = assignmentRoutesUser();

    $cases = [
        'a role that does not exist' => [$owner, 'nonexistent-role'],
        'the owner role by the owner' => [$owner, 'admin'],
        'an ordinary role by a holder of another role' => [$member, 'editor'],
        'the owner role by a holder of another role' => [$member, 'admin'],
        'an ordinary role by a user without a role' => [$stranger, 'editor'],
    ];

    $referenceBody = null;

    foreach ($cases as $name => [$actor, $slug]) {
        $response = assignmentRoutesSend($this, $action, $actor, $target->getKey(), $slug, session: assignmentRoutesConfirmedSession());
        $referenceBody ??= $response->getContent();

        expect($response->status())->toBe(403, "Case [{$name}] on [{$action}]")
            ->and($response->getContent())->toBe($referenceBody, "Case [{$name}] on [{$action}] body");
    }

    expect($target->refresh()->roles()->count())->toBe(0);
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
]);

it('checks the role before it looks the user up', function (string $action) {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    $member = assignmentRoutesUser();
    assignmentRoutesRole('manager')->users()->attach($member->getKey());
    assignmentRoutesRole('editor');
    $session = assignmentRoutesConfirmedSession();

    assignmentRoutesSend($this, $action, $member, 999999, 'editor', session: $session)->assertStatus(403);
    assignmentRoutesSend($this, $action, $owner, 999999, 'admin', session: $session)->assertStatus(403);
    assignmentRoutesSend($this, $action, $owner, 999999, 'editor', session: $session)->assertStatus(404);
    assignmentRoutesSend($this, $action, $owner, 'not-a-number', 'editor', session: $session)->assertStatus(404);
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
]);

it('applies authentication, confirmation and the admin limiter in that order and not the administrator check', function (string $routeName) {
    $route = Route::getRoutes()->getByName($routeName) ?? throw new RuntimeException("Route [{$routeName}] missing.");
    assert($route instanceof RoutingRoute);

    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $adminLimiterName = (string) config('identity.limiters.admin');
    $positions = array_flip($route->gatherMiddleware());
    $confirmation = app(ApiRoutes::class)->confirmation();

    if ($routeName === 'identity.assignable-roles.index') {
        expect($positions)->toHaveKey($authMiddleware)
            ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
            ->and($positions)->not->toHaveKey($confirmation)
            ->and($positions)->not->toHaveKey('identity.assignable-role')
            ->and($positions)->not->toHaveKey('identity.admin')
            ->and($positions[$authMiddleware])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
            ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();

        return;
    }

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey($confirmation)
        ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
        ->and($positions)->not->toHaveKey('identity.admin')
        ->and($positions[$authMiddleware])->toBeLessThan($positions[$confirmation])
        ->and($positions[$confirmation])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
        ->and($positions)->toHaveKey('identity.assignable-role')
        ->and($positions["throttle:{$adminLimiterName}"])->toBeLessThan($positions['identity.assignable-role'])
        ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();
})->with([
    'assign' => 'identity.users.roles.assign',
    'revoke' => 'identity.users.roles.revoke',
    'list' => 'identity.assignable-roles.index',
]);

it('throttles each route to the configured admin limit', function (string $action) {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    assignmentRoutesRole('editor');
    config()->set('identity.rate_limits.admin', ['attempts' => 2, 'decay_seconds' => 600]);

    if ($action === 'list') {
        assignmentRoutesSendIndex($this, $owner)->assertStatus(200);
        assignmentRoutesSendIndex($this, $owner)->assertStatus(200);
        assignmentRoutesSendIndex($this, $owner)->assertStatus(429);

        return;
    }

    foreach ([204, 204, 429] as $status) {
        assignmentRoutesSend($this, $action, $owner, assignmentRoutesUser()->getKey(), 'editor', session: assignmentRoutesConfirmedSession())->assertStatus($status);
    }
})->with([
    'assign' => 'assign',
    'revoke' => 'revoke',
    'list' => 'list',
]);

it('lists every role but the owner role for the owner, sorted, as role data', function () {
    /** @var TestCase $this */
    $owner = assignmentRoutesOwner();
    assignmentRoutesRole('beta', 'Beta Role', 'Beta description');
    assignmentRoutesRole('alpha', 'Alpha Role');
    assignmentRoutesRole('owner', 'Owner');

    $response = assignmentRoutesSendIndex($this, $owner);

    $response->assertOk();
    expect($response->json())->toBe([
        ['slug' => 'alpha', 'name' => 'Alpha Role', 'description' => null],
        ['slug' => 'beta', 'name' => 'Beta Role', 'description' => 'Beta description'],
        ['slug' => 'owner', 'name' => 'Owner', 'description' => null],
    ]);
});

it('lists nothing for a user who does not hold the owner role', function () {
    /** @var TestCase $this */
    $member = assignmentRoutesUser();
    assignmentRoutesRole('viewer')->users()->attach($member->getKey());
    assignmentRoutesRole('editor');

    $response = assignmentRoutesSendIndex($this, $member);

    $response->assertOk();
    expect($response->json())->toBe([]);
});
