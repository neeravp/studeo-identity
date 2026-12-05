<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Actions\HandOverAdministratorAction;
use Studeo\Identity\Events\AdministratorHandedOver;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\AdministratorRoleHandedOverNotification;
use Studeo\Identity\Notifications\AdministratorRoleReceivedNotification;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function createGlobalAdministrator(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $admin->forceFill(['email_verified_at' => now()])->save();
    $admin->refresh();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function createPlainUser(bool $verified = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $user->forceFill(['email_verified_at' => $verified ? now() : null])->save();
    $user->refresh();

    return $user;
}

it('hands the administrator role over to a verified user and answers 204 with an empty body', function () {
    /** @var TestCase $this */
    $admin = createGlobalAdministrator();
    $target = createPlainUser();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()]);

    $response->assertNoContent();
    expect($response->getContent())->toBe('');
});

it('leaves the target as the only holder of the administrator role after a handover', function () {
    /** @var TestCase $this */
    $admin = createGlobalAdministrator();
    $target = createPlainUser();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    $admin->refresh();
    $target->refresh();

    $role = Role::query()->where('slug', 'admin')->firstOrFail();
    assert($role instanceof Role);

    expect($target->hasRole('admin'))->toBeTrue()
        ->and($admin->hasRole('admin'))->toBeFalse()
        ->and($role->users()->count())->toBe(1)
        ->and($role->users()->first()?->getKey())->toBe($target->getKey());
});

it('dispatches the role revoked, role assigned and administrator handed over events after a handover', function () {
    /** @var TestCase $this */
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();
    $target = createPlainUser();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    Event::assertDispatched(UserRoleRevoked::class, function (UserRoleRevoked $event) use ($admin) {
        return $event->user->getKey() === $admin->getKey()
            && $event->roleSlug === 'admin'
            && $event->actorId === $admin->getAuthIdentifier();
    });

    Event::assertDispatched(UserRoleAssigned::class, function (UserRoleAssigned $event) use ($admin, $target) {
        return $event->user->getKey() === $target->getKey()
            && $event->roleSlug === 'admin'
            && $event->actorId === $admin->getAuthIdentifier();
    });

    Event::assertDispatched(AdministratorHandedOver::class, function (AdministratorHandedOver $event) use ($admin, $target) {
        return $event->fromUserId === $admin->getAuthIdentifier() && $event->toUserId === $target->getKey();
    });
});

it('notifies both users of a handover', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createGlobalAdministrator();
    $target = createPlainUser();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    Notification::assertSentTo($admin, AdministratorRoleHandedOverNotification::class);
    Notification::assertSentTo($target, AdministratorRoleReceivedNotification::class);
});

it('queues both handover notifications', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createGlobalAdministrator();
    $target = createPlainUser();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    Notification::assertSentTo($admin, AdministratorRoleHandedOverNotification::class, function ($notification) {
        return $notification instanceof ShouldQueue;
    });

    Notification::assertSentTo($target, AdministratorRoleReceivedNotification::class, function ($notification) {
        return $notification instanceof ShouldQueue;
    });
});

it('refuses a handover to a user whose email address is not verified with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();
    $unverifiedTarget = createPlainUser(verified: false);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $unverifiedTarget->getKey()]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'The user has not verified their email address.']);

    $admin->refresh();
    $unverifiedTarget->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($unverifiedTarget->hasRole('admin'))->toBeFalse();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
});

it('refuses a handover to a suspended user with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();
    $suspendedTarget = createPlainUser();
    UserProfile::query()->create([
        'user_id' => $suspendedTarget->getKey(),
        'username' => 'suspended_target',
        'suspended_at' => '2026-01-01 00:00:00',
    ]);

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $suspendedTarget->getKey()]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'The user is suspended.']);

    $admin->refresh();
    $suspendedTarget->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($suspendedTarget->hasRole('admin'))->toBeFalse();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
});

it('hands the administrator role over to a user whose profile is not suspended', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = createGlobalAdministrator();
    $target = createPlainUser();
    UserProfile::query()->create([
        'user_id' => $target->getKey(),
        'username' => 'active_target',
        'suspended_at' => null,
    ]);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    $admin->refresh();
    $target->refresh();
    expect($admin->hasRole('admin'))->toBeFalse()
        ->and($target->hasRole('admin'))->toBeTrue();
});

it('hands the role over under a configured admin role that is not named admin', function () {
    /** @var TestCase $this */
    Notification::fake();
    config()->set('identity.owner_role', 'site-owner');

    $admin = createGlobalAdministrator('site-owner');
    $target = createPlainUser();

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    $admin->refresh();
    $target->refresh();
    expect($admin->hasRole('site-owner'))->toBeFalse()
        ->and($target->hasRole('site-owner'))->toBeTrue();
});

it('refuses the handover action when the configured admin role is empty', function () {
    /** @var TestCase $this */
    $admin = createGlobalAdministrator();
    $target = createPlainUser();
    config()->set('identity.owner_role', '');

    expect(fn () => app(HandOverAdministratorAction::class)($admin, $target))
        ->toThrow(InvalidArgumentException::class, 'identity.owner_role');
});

it('refuses a handover to the administrator themselves with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $admin->getKey()]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'You already hold the administrator role.']);

    $admin->refresh();
    expect($admin->hasRole('admin'))->toBeTrue();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
});

it('refuses a handover to a user who already holds the administrator role with a 422 status code', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();
    $target = createPlainUser();
    $role = Role::query()->where('slug', 'admin')->firstOrFail();
    $role->users()->attach($target->getKey());

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'The user already holds the administrator role.']);

    $admin->refresh();
    $target->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($target->hasRole('admin'))->toBeTrue();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
});

it('refuses a handover to a user that does not exist with a 422 status code', function (int|string $targetKey) {
    /** @var TestCase $this */
    $admin = createGlobalAdministrator();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $targetKey]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user' => 'The selected user is invalid.']);
})->with([
    'missing' => 999999,
    'not a number' => 'abc',
    'out of range' => '9223372036854775808',
]);

it('refuses a handover request whose user field has the wrong type with a 422 status code', function (array $payload) {
    /** @var TestCase $this */
    $admin = createGlobalAdministrator();

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), $payload);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user']);
})->with([
    'absent' => [[]],
    'an array' => [['user' => ['invalid']]],
    'an empty string' => [['user' => '']],
]);

it('denies the handover with a 403 status code to a user without the administrator role', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    // Another administrator exists
    $admin = createGlobalAdministrator();
    $nonAdmin = createPlainUser();
    $target = createPlainUser();

    $response = $this->actingAs($nonAdmin)
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()]);

    $response->assertForbidden();

    $admin->refresh();
    $nonAdmin->refresh();
    $target->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($nonAdmin->hasRole('admin'))->toBeFalse()
        ->and($target->hasRole('admin'))->toBeFalse();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
});

it('rejects a handover from a guest with a 401 status code', function () {
    /** @var TestCase $this */
    Notification::fake();

    $response = $this->postJson(ApiPath::of('/identity/owner/handover'), ['user' => '1']);

    $response->assertUnauthorized();
    Notification::assertNothingSent();
});

it('requires recent confirmation for the handover', function (string $confirmationState) {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();
    $target = createPlainUser();
    $timeout = (int) config('identity.confirmation_timeout', 900);

    $session = match ($confirmationState) {
        'absent' => [],
        'expired' => ['auth.password_confirmed_at' => time() - ($timeout + 60)],
        default => [],
    };

    $response = $this->actingAs($admin)
        ->withSession($session)
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()]);

    $response->assertStatus(423);

    $admin->refresh();
    $target->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($target->hasRole('admin'))->toBeFalse();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
})->with([
    'absent' => 'absent',
    'expired' => 'expired',
]);

it('throttles handover requests to the configured admin limit', function () {
    /** @var TestCase $this */
    $admin = createGlobalAdministrator();

    config()->set('identity.rate_limits.admin', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $admin->getKey()])
        ->assertStatus(422);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $admin->getKey()])
        ->assertStatus(422);

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $admin->getKey()])
        ->assertStatus(429);
});

it('applies the owner middleware, confirmation and admin limiter to the handover route in that order, and not the administrator middleware', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.owner.handover') ?? throw new RuntimeException('Route [identity.owner.handover] missing.');
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $expectedConfirm = app(ApiRoutes::class)->confirmation();
    $adminLimiterName = (string) config('identity.limiters.admin');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey('identity.owner')
        ->and($positions)->not->toHaveKey('identity.admin')
        ->and($positions)->toHaveKey($expectedConfirm)
        ->and($positions)->toHaveKey("throttle:{$adminLimiterName}")
        ->and($positions['identity.owner'])->toBeLessThan($positions[$expectedConfirm])
        ->and($positions[$expectedConfirm])->toBeLessThan($positions["throttle:{$adminLimiterName}"])
        ->and(RateLimiter::limiter($adminLimiterName))->not->toBeNull();
});

it('refuses the handover action when a user without the administrator role calls it directly', function () {
    Notification::fake();
    Event::fake([
        UserRoleRevoked::class,
        UserRoleAssigned::class,
        AdministratorHandedOver::class,
    ]);

    $admin = createGlobalAdministrator();
    $nonAdmin = createPlainUser();
    $target = createPlainUser();

    expect(fn () => app(HandOverAdministratorAction::class)($nonAdmin, $target))
        ->toThrow(AuthorizationException::class);

    $admin->refresh();
    $nonAdmin->refresh();
    $target->refresh();
    expect($admin->hasRole('admin'))->toBeTrue()
        ->and($nonAdmin->hasRole('admin'))->toBeFalse()
        ->and($target->hasRole('admin'))->toBeFalse();

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserRoleRevoked::class);
    Event::assertNotDispatched(UserRoleAssigned::class);
    Event::assertNotDispatched(AdministratorHandedOver::class);
});

it('takes the role away from the former holder so that a second handover by that user answers 403', function () {
    /** @var TestCase $this */
    $formerAdmin = createGlobalAdministrator();
    $target = createPlainUser();
    $thirdUser = createPlainUser();

    $this->actingAs($formerAdmin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $target->getKey()])
        ->assertNoContent();

    $this->actingAs($formerAdmin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/owner/handover'), ['user' => (string) $thirdUser->getKey()])
        ->assertForbidden();
});
