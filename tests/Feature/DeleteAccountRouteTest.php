<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Events\DeletingAccount;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

function deleteAccountRouteCreateUser(bool $withProfile = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($withProfile) {
        UserProfile::query()->create([
            'user_id' => $user->getKey(),
            'username' => 'del_acc_'.$user->getKey(),
        ]);
    }

    return $user;
}

/**
 * @return array{'auth.password_confirmed_at': int}
 */
function deleteAccountRouteConfirmedSession(): array
{
    return ['auth.password_confirmed_at' => now()->unix()];
}

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->deleteJson(ApiPath::of('/identity/account'))->assertUnauthorized();
});

it('requires recent confirmation and answers 423 without it', function (string $confirmationState) {
    /** @var TestCase $this */
    $user = deleteAccountRouteCreateUser();
    $timeout = (int) config('identity.confirmation_timeout', 900);

    $session = match ($confirmationState) {
        'missing' => [],
        'expired' => ['auth.password_confirmed_at' => now()->unix() - ($timeout + 60)],
        default => [],
    };

    $response = $this->actingAs($user)
        ->withSession($session)
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertStatus(423);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeTrue();
})->with([
    'missing' => 'missing',
    'expired' => 'expired',
]);

it('answers 204 and deletes the signed-in user', function () {
    /** @var TestCase $this */
    $user = deleteAccountRouteCreateUser();

    $response = $this->actingAs($user)
        ->withSession(deleteAccountRouteConfirmedSession())
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertNoContent();

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('answers 422 under user and keeps the account when the user is the only holder of the owner role', function () {
    /** @var TestCase $this */
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);

    $user = deleteAccountRouteCreateUser();
    $role->users()->attach($user->getKey());

    $response = $this->actingAs($user)
        ->withSession(deleteAccountRouteConfirmedSession())
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user']);

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeTrue();
});

it('answers 422 under user with the reason of a veto and keeps the account', function () {
    /** @var TestCase $this */
    $user = deleteAccountRouteCreateUser();

    Event::listen(DeletingAccount::class, function (DeletingAccount $event): void {
        $event->veto('Open invoices');
    });

    $response = $this->actingAs($user)
        ->withSession(deleteAccountRouteConfirmedSession())
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertStatus(422);

    expect($response->json('errors.user.0'))->toBe('Open invoices')
        ->and(DB::table('users')->where('id', $user->getKey())->exists())->toBeTrue();
});

it('applies authentication then confirmation then the sensitive limiter', function () {
    $routes = Route::getRoutes();
    $route = $routes->getByName('identity.account.destroy') ?? throw new RuntimeException('Route missing.');
    assert($route instanceof RoutingRoute);

    $middleware = $route->gatherMiddleware();
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.config('fortify.guard');
    $confirmMiddleware = app(ApiRoutes::class)->confirmation();
    $limiterName = (string) config('identity.limiters.sensitive');
    $positions = array_flip($middleware);

    expect($positions)->toHaveKey($authMiddleware)
        ->and($positions)->toHaveKey($confirmMiddleware)
        ->and($positions)->toHaveKey("throttle:{$limiterName}")
        ->and($positions[$authMiddleware])->toBeLessThan($positions[$confirmMiddleware])
        ->and($positions[$confirmMiddleware])->toBeLessThan($positions["throttle:{$limiterName}"])
        ->and(RateLimiter::limiter($limiterName))->not->toBeNull();
});

it('ends the session of the request after the deletion', function () {
    /** @var TestCase $this */
    $user = deleteAccountRouteCreateUser();

    $session = array_merge(deleteAccountRouteConfirmedSession(), ['probe' => 'value']);

    $response = $this->actingAs($user)
        ->withSession($session)
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertNoContent()
        ->assertSessionMissing('probe');
});

it('gives the browser a new CSRF token after the deletion', function () {
    /** @var TestCase $this */
    $user = deleteAccountRouteCreateUser();

    $session = array_merge(deleteAccountRouteConfirmedSession(), ['_token' => 'old-token-value']);

    $response = $this->actingAs($user)
        ->withSession($session)
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertNoContent();

    $newToken = app('session.store')->token();

    expect($newToken)->toBeString()
        ->and($newToken)->not->toBeEmpty()
        ->and($newToken)->not->toBe('old-token-value');
});

it('does not bring the deleted user back when the user model holds a remember token', function () {
    /** @var TestCase $this */
    $user = deleteAccountRouteCreateUser();
    $user->setRememberToken('remember-token-value');
    $user->save();

    $response = $this->actingAs($user)
        ->withSession(deleteAccountRouteConfirmedSession())
        ->deleteJson(ApiPath::of('/identity/account'));

    $response->assertNoContent();

    expect(DB::table('users')->where('id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->exists())->toBeFalse();
});

it('signs the guard out so that no session row names the deleted user', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', 'database');

    try {
        $user = deleteAccountRouteCreateUser();

        $response = $this->actingAs($user)
            ->withSession(deleteAccountRouteConfirmedSession())
            ->deleteJson(ApiPath::of('/identity/account'));

        $response->assertNoContent();

        expect(DB::table('sessions')->where('user_id', $user->getKey())->exists())->toBeFalse();
    } finally {
        config()->set('session.driver', $originalDriver);
    }
});
