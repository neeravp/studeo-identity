<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Support\PasswordConfirmation;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

it('rejects confirmation-protected actions when recent password confirmation has expired', function () {
    /** @var TestCase $this */
    $middleware = app(PasswordConfirmation::class)->middleware();

    Route::get('/test-password-confirmed-action', fn () => response()->json(['status' => 'confirmed']))
        ->middleware(['web', 'auth', $middleware]);

    $user = HostUser::factory()->create();
    $timeout = (int) config('identity.confirmation_timeout', 900);
    $timestamp = (int) now()->timestamp;

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp - ($timeout + 60)])
        ->getJson('/test-password-confirmed-action')
        ->assertStatus(423);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->getJson('/test-password-confirmed-action')
        ->assertOk()
        ->assertJson(['status' => 'confirmed']);
});

it('builds the confirmation middleware with the configured timeout passed explicitly', function () {
    config()->set('identity.confirmation_timeout', 1200);

    $helper = app(PasswordConfirmation::class);

    expect($helper->middleware())->toBe('password.confirm:,1200');
});

it('refuses to build the confirmation middleware when the timeout is missing', function () {
    config()->offsetUnset('identity.confirmation_timeout');

    try {
        expect(fn () => app(PasswordConfirmation::class)->middleware())
            ->toThrow(RuntimeException::class, 'identity.confirmation_timeout');
    } finally {
        config()->set('identity.confirmation_timeout', 900);
    }
});

it('confirms the password of the signed-in user and answers 201 with an empty body', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);

    $response = $this->actingAs($user)->postJson('/user/confirm-password', ['password' => 'ValidPassword123']);

    $response->assertCreated();
    expect($response->json())->toBe('');
    $response->assertSessionHas('auth.password_confirmed_at');
});

it('refuses a wrong password with 422 under password and stores no confirmation', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);

    $response = $this->actingAs($user)->postJson('/user/confirm-password', ['password' => 'WrongPassword123']);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['password']);
    $response->assertSessionMissing('auth.password_confirmed_at');
});

it('refuses the password of another user and stores no confirmation', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make('ValidPassword123')]);
    HostUser::factory()->create(['password' => Hash::make('OtherPassword456')]);

    $response = $this->actingAs($user)->postJson('/user/confirm-password', ['password' => 'OtherPassword456']);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['password']);
    $response->assertSessionMissing('auth.password_confirmed_at');
});
