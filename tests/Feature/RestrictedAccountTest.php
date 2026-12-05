<?php

declare(strict_types=1);

use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Studeo\Identity\Http\Middleware\EnsureAccountIsNotRestricted;
use Studeo\Identity\Http\Middleware\EnsureUserIsNotSuspended;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

function restrictedAccountUser(?string $changeRequiredAt, ?string $suspendedAt = null): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('CurrentValidPassword123')]);

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'restricted_'.$user->getKey(),
        'password_change_required_at' => $changeRequiredAt,
        'suspended_at' => $suspendedAt,
    ]);

    return $user;
}

it('answers 428 with a code to a JSON request of a user who must change the password', function () {
    /** @var TestCase $this */
    $this->actingAs(restrictedAccountUser(now()->toISOString()), (string) config('fortify.guard'));

    $this->getJson(ApiPath::of('/identity/profile'))
        ->assertStatus(428)
        ->assertExactJson([
            'message' => __('You must change your password before you continue.'),
            'code' => 'password_change_required',
        ]);
});

it('answers the 428 status page to a page request when no redirect route is configured', function () {
    /** @var TestCase $this */
    $this->actingAs(restrictedAccountUser(now()->toISOString()), (string) config('fortify.guard'));

    $this->get(ApiPath::of('/identity/profile'))->assertStatus(428);
});

it('sends a page request to the configured route and lets that route through', function () {
    /** @var TestCase $this */
    Route::middleware('web')->get('/host/password', fn (): string => 'host page')->name('host.password');
    app('router')->getRoutes()->refreshNameLookups();
    config()->set('identity.redirect_routes.for_password_change', 'host.password');
    $this->actingAs(restrictedAccountUser(now()->toISOString()), (string) config('fortify.guard'));

    $this->get('/user/two-factor-secret-key')->assertRedirect(route('host.password'));
    $this->get('/host/password')->assertOk();
});

it('answers a JSON request 428 even when a redirect route is configured', function () {
    /** @var TestCase $this */
    config()->set('identity.redirect_routes.for_password_change', 'host.password');
    $this->actingAs(restrictedAccountUser(now()->toISOString()), (string) config('fortify.guard'));

    $this->getJson(ApiPath::of('/identity/profile'))->assertStatus(428)->assertJson(['code' => 'password_change_required']);
});

it('lets a user through whose profile does not require a change', function () {
    /** @var TestCase $this */
    restrictedAccountUser(now()->toISOString());
    $this->actingAs(restrictedAccountUser(null), (string) config('fortify.guard'));

    $this->getJson('/user/confirmed-password-status')->assertOk();
});

it('lets a user without a profile through', function () {
    /** @var TestCase $this */
    $this->actingAs(HostUser::factory()->create(), (string) config('fortify.guard'));

    $this->getJson('/user/confirmed-password-status')->assertOk();
});

it('leaves a guest to the route\'s own answer', function () {
    /** @var TestCase $this */
    restrictedAccountUser(now()->toISOString());

    $this->getJson('/user/confirmed-password-status')->assertStatus(401);
});

it('ends the restriction when the user changes the password through the allowed route', function () {
    /** @var TestCase $this */
    $this->actingAs(restrictedAccountUser(now()->toISOString()), (string) config('fortify.guard'));
    $this->getJson(ApiPath::of('/identity/profile'))->assertStatus(428);

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->putJson('/user/password', [
            'current_password' => 'CurrentValidPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ])
        ->assertSuccessful();

    $this->getJson(ApiPath::of('/identity/profile'))->assertOk();
});

it('lets a signed-in user who must change the password cancel an email change through the signed link', function () {
    /** @var TestCase $this */
    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    app('router')->getRoutes()->refreshNameLookups();
    $user = restrictedAccountUser(now()->toISOString());
    $change = PendingEmailChange::query()->create([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => $user->email,
        'requested_at' => now(),
    ]);
    $this->actingAs($user, (string) config('fortify.guard'));

    $url = URL::temporarySignedRoute('identity.email-change.cancel', now()->addMinutes(60), ['change' => $change->getKey()]);

    $this->getJson($url)->assertNoContent();
    expect(PendingEmailChange::query()->whereKey($change->getKey())->exists())->toBeFalse();
});

it('lets a suspension answer before the restriction', function () {
    /** @var TestCase $this */
    $this->actingAs(restrictedAccountUser(now()->toISOString(), now()->toISOString()), (string) config('fortify.guard'));

    $this->getJson(ApiPath::of('/identity/profile'))->assertStatus(403);
});

it('appends the middleware to the web group after the suspension check', function () {
    /** @var TestCase $this */
    $this->getJson('/user/confirmed-password-status');

    $route = app('router')->getRoutes()->getByName('password.confirmation')
        ?? throw new RuntimeException('Route [password.confirmation] not found.');
    $positions = array_flip(app('router')->gatherRouteMiddleware($route));

    expect($positions)->toHaveKeys([AuthenticateSession::class, EnsureUserIsNotSuspended::class, EnsureAccountIsNotRestricted::class])
        ->and($positions[EnsureUserIsNotSuspended::class])->toBeLessThan($positions[EnsureAccountIsNotRestricted::class]);
});
