<?php

declare(strict_types=1);

use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ResetPasswordAction;
use Studeo\Identity\Data\ResetPasswordInput;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUserWithoutPasswordCast;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

it('resets the password of the given user to a new password that meets the rules', function () {
    $user = HostUser::factory()->create([
        'password' => Hash::make('OldValidPassword123'),
    ]);

    $model = HostUserWithoutPasswordCast::query()->findOrFail((int) $user->getKey());

    $action = app(ResetPasswordAction::class);
    $action($model, ResetPasswordInput::fromValidated([
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]));

    $storedPassword = (string) DB::table($model->getTable())
        ->where($model->getKeyName(), $model->getKey())
        ->value('password');

    expect($storedPassword)->not->toBe('NewValidPassword123')
        ->and(Hash::check('NewValidPassword123', $storedPassword))->toBeTrue();
});

it('refuses a reset password that fails the password rules', function () {
    $user = HostUser::factory()->create([
        'password' => Hash::make('OldValidPassword123'),
    ]);

    $action = app(ResetPasswordAction::class);

    $errors = null;
    try {
        $action($user, ResetPasswordInput::fromValidated([
            'password' => 'short1',
            'password_confirmation' => 'short1',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('password');
});

it('refuses a reset password whose confirmation does not match', function () {
    $user = HostUser::factory()->create([
        'password' => Hash::make('OldValidPassword123'),
    ]);

    $action = app(ResetPasswordAction::class);

    $errors = null;
    try {
        $action($user, ResetPasswordInput::fromValidated([
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'MismatchPassword123',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('password');
});

it('sends a password reset link to a registered email address', function () {
    /** @var TestCase $this */
    Notification::fake();

    $user = HostUser::factory()->create([
        'email' => 'registered@example.com',
    ]);

    $response = $this->postJson('/forgot-password', [
        'email' => 'registered@example.com',
    ]);

    $response->assertOk()
        ->assertJson(['message' => trans(Password::RESET_LINK_SENT)]);

    Notification::assertSentTo($user, ResetPasswordNotification::class);
});

it('returns a generic success response when requesting a password reset for an unregistered email', function () {
    /** @var TestCase $this */
    Notification::fake();

    $response = $this->postJson('/forgot-password', [
        'email' => 'unregistered@example.com',
    ]);

    $response->assertOk()
        ->assertJson(['message' => trans(Password::RESET_LINK_SENT)]);

    Notification::assertNothingSent();
});

it('returns a generic success response when requesting a password reset for a throttled email', function () {
    /** @var TestCase $this */
    Notification::fake();

    $user = HostUser::factory()->create([
        'email' => 'throttled@example.com',
    ]);

    $firstResponse = $this->postJson('/forgot-password', [
        'email' => 'throttled@example.com',
    ]);
    $firstResponse->assertOk()
        ->assertJson(['message' => trans(Password::RESET_LINK_SENT)]);

    $secondResponse = $this->postJson('/forgot-password', [
        'email' => 'throttled@example.com',
    ]);
    $secondResponse->assertOk()
        ->assertJson(['message' => trans(Password::RESET_LINK_SENT)]);

    Notification::assertSentTimes(ResetPasswordNotification::class, 1);
});

it('throttles password reset requests to the configured limit per IP address', function () {
    /** @var TestCase $this */
    config()->set('identity.rate_limits.password_reset', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->postJson('/forgot-password', ['email' => 'req1@example.com'])->assertOk();
    $this->postJson('/forgot-password', ['email' => 'req2@example.com'])->assertOk();
    $this->postJson('/forgot-password', ['email' => 'req3@example.com'])->assertStatus(429);
});

it('resets a password when provided a valid token and new password meeting complexity rules', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email' => 'resetme@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);

    $token = Password::createToken($user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'resetme@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertOk()
        ->assertJson(['message' => trans(Password::PASSWORD_RESET)]);

    $model = HostUserWithoutPasswordCast::query()->findOrFail((int) $user->getKey());
    $stored = (string) DB::table($model->getTable())
        ->where($model->getKeyName(), $model->getKey())
        ->value('password');

    expect($stored)->not->toBe('NewValidPassword123')
        ->and(Hash::check('NewValidPassword123', $stored))->toBeTrue();
});

it('refuses a password reset when the new password fails the password rules', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email' => 'resetbad@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);

    $token = Password::createToken($user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'resetbad@example.com',
        'password' => 'short1',
        'password_confirmation' => 'short1',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['password']);
});

it('normalizes invalid user to invalid token error on password reset', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email' => 'knownuser@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);

    $unknownResponse = $this->postJson('/reset-password', [
        'token' => 'invalid-token',
        'email' => 'unknownuser@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $wrongTokenResponse = $this->postJson('/reset-password', [
        'token' => 'wrong-token',
        'email' => 'knownuser@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $unknownResponse->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
    $wrongTokenResponse->assertStatus(422)
        ->assertJsonValidationErrors(['email']);

    expect($unknownResponse->json('errors.email.0'))->toBe(trans(Password::INVALID_TOKEN))
        ->and($wrongTokenResponse->json('errors.email.0'))->toBe(trans(Password::INVALID_TOKEN))
        ->and($unknownResponse->json('errors.email'))->toBe($wrongTokenResponse->json('errors.email'));
});
