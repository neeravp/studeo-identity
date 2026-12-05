<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Studeo\Identity\Exceptions\AccountSuspendedException;
use Studeo\Identity\Fortify\RefuseSuspendedPasskeyLogin;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * @param  array<string, mixed>  $attributes
 */
function signInCreateUser(array $attributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create($attributes);

    return $user;
}

function signInCreateProfile(HostUser $user, ?string $suspendedAt = null, ?string $username = null): UserProfile
{
    $username ??= 'signin_user_'.$user->getKey();

    /** @var UserProfile $profile */
    $profile = UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => $username,
        'suspended_at' => $suspendedAt,
    ]);

    return $profile;
}

function signInCreatePasskey(HostUser $user): Passkey
{
    /** @var Passkey $passkey */
    $passkey = $user->passkeys()->create([
        'name' => 'Sign-In Test Passkey',
        'credential_id' => 'cred-signin-'.$user->getKey().'-'.uniqid(),
        'credential' => ['type' => 'public-key'],
    ]);

    return $passkey;
}

it('refuses a suspended user who gives the right password with the suspended message', function () {
    /** @var TestCase $this */
    $user = signInCreateUser(['password' => Hash::make('ValidPassword123')]);
    signInCreateProfile($user, suspendedAt: now()->toISOString());

    $response = $this->postJson('/login', [
        'login_identifier' => $user->email,
        'password' => 'ValidPassword123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['login_identifier' => __('Your account is suspended.')]);
    $this->assertGuest();
});

it('refuses a suspended user who signs in with the username', function () {
    /** @var TestCase $this */
    $user = signInCreateUser(['password' => Hash::make('ValidPassword123')]);
    signInCreateProfile($user, suspendedAt: now()->toISOString(), username: 'suspended_user');

    $response = $this->postJson('/login', [
        'login_identifier' => 'suspended_user',
        'password' => 'ValidPassword123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['login_identifier' => __('Your account is suspended.')]);
    $this->assertGuest();
});

it('keeps the uniform answer for a suspended user who gives a wrong password', function () {
    /** @var TestCase $this */
    $user = signInCreateUser(['password' => Hash::make('ValidPassword123')]);
    signInCreateProfile($user, suspendedAt: now()->toISOString());

    $unknownResponse = $this->postJson('/login', [
        'login_identifier' => 'nonexistent@example.com',
        'password' => 'WrongPassword123',
    ])->assertStatus(422);

    $suspendedResponse = $this->postJson('/login', [
        'login_identifier' => $user->email,
        'password' => 'WrongPassword123',
    ])->assertStatus(422);

    expect($suspendedResponse->json())->toBe($unknownResponse->json())
        ->and($suspendedResponse->json())->not->toContain(__('Your account is suspended.'));
    $this->assertGuest();
});

it('lets a reinstated user sign in again', function () {
    /** @var TestCase $this */
    $user = signInCreateUser(['password' => Hash::make('ValidPassword123')]);
    signInCreateProfile($user, suspendedAt: null);

    $response = $this->postJson('/login', [
        'login_identifier' => $user->email,
        'password' => 'ValidPassword123',
    ]);

    $response->assertSuccessful();
    $this->assertAuthenticatedAs($user);
});

it('lets a user without a profile sign in', function () {
    /** @var TestCase $this */
    $user = signInCreateUser(['password' => Hash::make('ValidPassword123')]);

    $response = $this->postJson('/login', [
        'login_identifier' => $user->email,
        'password' => 'ValidPassword123',
    ]);

    $response->assertSuccessful();
    $this->assertAuthenticatedAs($user);
});

it('refuses a suspended user who has two-factor enabled before any challenge', function () {
    /** @var TestCase $this */
    Event::fake([Login::class]);

    $user = signInCreateUser([
        'email' => 'twofactor_suspended@example.com',
        'password' => Hash::make('ValidPassword123'),
        'two_factor_secret' => 'encrypted-secret',
        'two_factor_confirmed_at' => now(),
    ]);
    signInCreateProfile($user, suspendedAt: now()->toISOString());

    $response = $this->postJson('/login', [
        'login_identifier' => 'twofactor_suspended@example.com',
        'password' => 'ValidPassword123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['login_identifier' => __('Your account is suspended.')])
        ->assertJsonMissing(['two_factor' => true]);

    $this->assertGuest();
    $response->assertSessionMissing('login.id');
    Event::assertNotDispatched(Login::class);
});

it('refuses a passkey sign-in of a suspended user with the suspended message under credential', function () {
    $activeUser = signInCreateUser();
    signInCreateProfile($activeUser, suspendedAt: null);
    $activePasskey = signInCreatePasskey($activeUser);

    $suspendedUser = signInCreateUser();
    signInCreateProfile($suspendedUser, suspendedAt: now()->toISOString());
    $suspendedPasskey = signInCreatePasskey($suspendedUser);

    $action = app(RefuseSuspendedPasskeyLogin::class);
    $request = Request::create('/passkeys/login', 'POST');

    expect($action($request, $activeUser, $activePasskey))->toBeTrue();

    $caught = null;
    try {
        $action($request, $suspendedUser, $suspendedPasskey);
    } catch (AccountSuspendedException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AccountSuspendedException::class);
    assert($caught instanceof AccountSuspendedException);
    expect($caught->errors())->toHaveKey('credential')
        ->and($caught->errors()['credential'])->toContain(__('Your account is suspended.'));
});

it('registers the passkey login guard in the provider', function () {
    $suspendedUser = signInCreateUser();
    signInCreateProfile($suspendedUser, suspendedAt: now()->toISOString());
    $suspendedPasskey = signInCreatePasskey($suspendedUser);

    $request = Request::create('/passkeys/login', 'POST');

    $caught = null;
    try {
        Passkeys::allowsLogin($request, $suspendedPasskey);
    } catch (AccountSuspendedException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AccountSuspendedException::class);
    assert($caught instanceof AccountSuspendedException);
    expect($caught->errors())->toHaveKey('credential')
        ->and($caught->errors()['credential'])->toContain(__('Your account is suspended.'));
});

it('does not refuse a user because another user is suspended', function () {
    /** @var TestCase $this */
    $suspendedUser = signInCreateUser(['password' => Hash::make('ValidPassword123')]);
    signInCreateProfile($suspendedUser, suspendedAt: now()->toISOString(), username: 'user_a');

    $activeUser = signInCreateUser(['password' => Hash::make('ValidPassword123')]);
    signInCreateProfile($activeUser, suspendedAt: null, username: 'user_b');

    $response = $this->postJson('/login', [
        'login_identifier' => $activeUser->email,
        'password' => 'ValidPassword123',
    ]);

    $response->assertSuccessful();
    $this->assertAuthenticatedAs($activeUser);
});
