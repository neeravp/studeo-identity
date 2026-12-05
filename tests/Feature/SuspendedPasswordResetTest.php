<?php

declare(strict_types=1);

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ResendInvitationAction;
use Studeo\Identity\Actions\ResetPasswordAction;
use Studeo\Identity\Data\ResetPasswordInput;
use Studeo\Identity\Events\UserInvited;
use Studeo\Identity\Http\Middleware\RefuseSuspendedPasswordReset;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

function suspendedResetUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => 'suspended@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_reset_'.$user->getKey(),
        'suspended_at' => now(),
    ]);

    return $user;
}

function storedPasswordOf(HostUser $user): string
{
    return (string) DB::table($user->getTable())
        ->where($user->getKeyName(), $user->getKey())
        ->value('password');
}

it('answers a reset link request for a suspended user like one for an unknown address and sends no mail', function (string $spelling) {
    /** @var TestCase $this */
    Notification::fake();
    suspendedResetUser();

    $unknown = $this->postJson('/forgot-password', ['email' => 'nobody@example.com']);
    $suspended = $this->postJson('/forgot-password', ['email' => $spelling]);

    $suspended->assertOk();
    expect($suspended->json())->toBe($unknown->json());
    Notification::assertNothingSent();
})->with([
    'exact' => 'suspended@example.com',
    'in capitals' => 'Suspended@EXAMPLE.com',
]);

it('answers a browser reset link request for a suspended user like one for an unknown address', function () {
    /** @var TestCase $this */
    Notification::fake();
    suspendedResetUser();

    $unknown = $this->from('/forgot')->post('/forgot-password', ['email' => 'nobody@example.com']);
    $suspended = $this->from('/forgot')->post('/forgot-password', ['email' => 'suspended@example.com']);

    $suspended->assertRedirect('/forgot')
        ->assertSessionHas('status', trans(Password::RESET_LINK_SENT));
    expect($suspended->headers->get('Location'))->toBe($unknown->headers->get('Location'));
    Notification::assertNothingSent();
});

it('takes the minimum time of the password broker to answer a reset link request for a suspended user', function () {
    /** @var TestCase $this */
    Notification::fake();
    suspendedResetUser();

    $start = microtime(true);
    $this->postJson('/forgot-password', ['email' => 'suspended@example.com'])->assertOk();

    expect(microtime(true) - $start)->toBeGreaterThan(0.15);
});

it('refuses a reset for a suspended user with a valid token like an invalid token and leaves the password', function (string $spelling) {
    /** @var TestCase $this */
    Event::fake([PasswordReset::class]);
    $user = suspendedResetUser();
    $token = Password::createToken($user);

    $unknown = $this->postJson('/reset-password', [
        'token' => 'invalid-token',
        'email' => 'nobody@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);
    $suspended = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => $spelling,
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $suspended->assertStatus(422)->assertJsonValidationErrors(['email']);
    expect($suspended->json('errors.email'))->toBe($unknown->json('errors.email'))
        ->and(Hash::check('OldPassword123', storedPasswordOf($user)))->toBeTrue();
    Event::assertNotDispatched(PasswordReset::class);
})->with([
    'exact' => 'suspended@example.com',
    'in capitals' => 'Suspended@EXAMPLE.com',
]);

it('refuses a browser reset for a suspended user with a valid token like an invalid token', function (string $spelling) {
    /** @var TestCase $this */
    $user = suspendedResetUser();
    $token = Password::createToken($user);

    $unknown = $this->from('/reset')->post('/reset-password', [
        'token' => 'invalid-token',
        'email' => 'nobody@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);
    $suspended = $this->from('/reset')->post('/reset-password', [
        'token' => $token,
        'email' => $spelling,
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $suspended->assertRedirect('/reset')
        ->assertSessionHasErrors(['email' => trans(Password::INVALID_TOKEN)])
        ->assertSessionHasInput('email', 'suspended@example.com')
        ->assertSessionMissing('_old_input.token');
    expect($suspended->headers->get('Location'))->toBe($unknown->headers->get('Location'))
        ->and(Hash::check('OldPassword123', storedPasswordOf($user)))->toBeTrue();
})->with([
    'exact' => 'suspended@example.com',
    'in capitals' => 'Suspended@EXAMPLE.com',
]);

it('refuses to reset the password of a suspended user when the Action is called directly', function () {
    /** @var TestCase $this */
    $user = suspendedResetUser();

    $thrown = null;

    try {
        app(ResetPasswordAction::class)($user, ResetPasswordInput::fromValidated([
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ]));
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($thrown?->errors())->toBe(['email' => [trans(Password::INVALID_TOKEN)]])
        ->and(Hash::check('OldPassword123', storedPasswordOf($user)))->toBeTrue();
});

it('refuses to resend an invitation to a suspended user and sends nothing', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([UserInvited::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create(['email' => 'invitedsuspended@example.com']);
    app(UserProfileAllocator::class)->allocate($user, now()->subDay());
    DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update(['suspended_at' => now()]);
    $invitedAt = DB::table('identity_user_profiles')->where('user_id', $user->getKey())->value('invited_at');

    $action = app(ResendInvitationAction::class);

    expect(fn () => $action($admin, $user))->toThrow(ValidationException::class);

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserInvited::class);
    expect(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->value('invited_at'))->toBe($invitedAt);
});

it('refuses a password reset flow name that it does not know', function () {
    /** @var TestCase $this */
    $middleware = app(RefuseSuspendedPasswordReset::class);

    expect(fn () => $middleware->handle(
        Request::create('/forgot-password', 'POST'),
        fn () => response('passed'),
        'other',
    ))->toThrow(InvalidArgumentException::class);
});
