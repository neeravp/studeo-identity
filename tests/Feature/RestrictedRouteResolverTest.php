<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Identity;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\RequestRoute;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * A page that a restricted account does not reach, and a user who must change the password. The route answers 'reached' when nothing refuses it first.
 */
function resolverProbe(TestCase $test): void
{
    Route::middleware('web')->post('/host/update', fn (): string => 'reached')->name('host.update');
    app('router')->getRoutes()->refreshNameLookups();

    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => 'resolver_'.$user->getKey(), 'password_change_required_at' => now()->toISOString()]);
    $test->actingAs($user, (string) config('fortify.guard'));
}

function notAName(): mixed
{
    return 5;
}

afterEach(function () {
    Identity::flushState();
});

it('refuses a restricted account on a route that is on no list when no resolver is registered', function () {
    /** @var TestCase $this */
    resolverProbe($this);

    $this->postJson('/host/update')->assertStatus(428);
});

it('judges the request by the route name that the resolver gives', function () {
    /** @var TestCase $this */
    resolverProbe($this);
    Identity::resolveRestrictedRouteUsing(fn (Request $request) => 'user-password.update');

    $this->postJson('/host/update')->assertOk();
});

it('keeps refusing when the resolver names a route that is on no list', function () {
    /** @var TestCase $this */
    resolverProbe($this);
    Identity::resolveRestrictedRouteUsing(fn (Request $request) => 'host.other');

    $this->postJson('/host/update')->assertStatus(428);
});

it('leaves the route of the request to count when the resolver has no answer', function () {
    /** @var TestCase $this */
    resolverProbe($this);
    Identity::resolveRestrictedRouteUsing(fn (Request $request): ?string => null);

    $this->postJson('/host/update')->assertStatus(428);

    Route::middleware('web')->post('/host/password', fn (): string => 'reached')->name('user-password.update.copy');
    config()->set('identity.redirect_routes.for_password_change', 'user-password.update.copy');
    app('router')->getRoutes()->refreshNameLookups();

    $this->postJson('/host/password')->assertOk();
});

it('gives the resolver the request', function () {
    /** @var TestCase $this */
    resolverProbe($this);
    $seen = [];
    Identity::resolveRestrictedRouteUsing(function (Request $request) use (&$seen): ?string {
        $seen[] = $request->path();

        return null;
    });

    $this->postJson('/host/update');

    expect($seen)->toBe(['host/update']);
});

it('refuses a resolver that gives something other than a name or null', function () {
    RequestRoute::resolveUsing(fn (Request $request) => notAName());

    expect(fn () => (new RequestRoute)->nameOf(Request::create('/')))->toThrow(RuntimeException::class, 'route name or null');
});

it('forgets the resolver when the state is flushed', function () {
    RequestRoute::resolveUsing(fn (Request $request) => 'host.named');
    Identity::flushState();

    expect((new RequestRoute)->nameOf(Request::create('/')))->toBeNull();
});
