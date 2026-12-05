<?php

declare(strict_types=1);

use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);

    // Host's own login route (decision 85: AuthenticateSession redirects here on logout even for JSON requests).
    Route::get('/login-page', fn () => response(''))->name('login');
    app('router')->getRoutes()->refreshNameLookups();
});

it('automatically appends AuthenticateSession middleware to the web group', function () {
    /** @var TestCase $this */
    $this->getJson('/user/confirmed-password-status');

    $webMiddleware = app('router')->getMiddlewareGroups()['web'] ?? [];

    $occurrences = count(array_keys($webMiddleware, AuthenticateSession::class, true));

    expect($occurrences)->toBe(1);

    $route = app('router')->getRoutes()->getByName('password.confirmation') ?? throw new RuntimeException('Route [password.confirmation] not found.');
    $stack = app('router')->gatherRouteMiddleware($route);

    $positions = array_flip($stack);
    expect($positions)->toHaveKeys([StartSession::class, AuthenticateSession::class])
        ->and($positions[StartSession::class])->toBeLessThan($positions[AuthenticateSession::class]);
});

it('keeps the session that changed the password signed in', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email' => 'keepsession@example.com',
        'password' => Hash::make('CurrentPassword123'),
    ]);

    $this->postJson('/login', [
        'login_identifier' => 'keepsession@example.com',
        'password' => 'CurrentPassword123',
    ])->assertOk();

    $timestamp = (int) now()->timestamp;

    $this->withSession(['auth.password_confirmed_at' => $timestamp])
        ->putJson('/user/password', [
            'current_password' => 'CurrentPassword123',
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertOk();

    $this->getJson('/user/confirmed-password-status')
        ->assertOk();

    $this->assertAuthenticatedAs($user);
});

it('invalidates other sessions after password update on any session driver', function (string $driver) {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', $driver);
    app('session')->setDefaultDriver($driver);

    try {
        $user = HostUser::factory()->create([
            'email' => "update_{$driver}@example.com",
            'password' => Hash::make('Password123456'),
        ]);

        $this->postJson('/login', [
            'login_identifier' => "update_{$driver}@example.com",
            'password' => 'Password123456',
        ])->assertOk();

        $deviceSessionData = session()->all();

        expect($deviceSessionData)->toHaveKey('password_hash_web');

        session()->invalidate();
        Auth::forgetGuards();

        $tamperedSessionData = array_merge($deviceSessionData, ['password_hash_web' => 'tampered']);
        $response = $this->withSession($tamperedSessionData)
            ->getJson('/user/confirmed-password-status');

        $webMiddleware = app('router')->getMiddlewareGroups()['web'] ?? [];
        $occurrences = count(array_keys($webMiddleware, AuthenticateSession::class, true));
        expect($occurrences)->toBe(1);

        $route = app('router')->getRoutes()->getByName('password.confirmation') ?? throw new RuntimeException('Route [password.confirmation] not found.');
        $stack = app('router')->gatherRouteMiddleware($route);
        $positions = array_flip($stack);
        expect($positions)->toHaveKeys([StartSession::class, AuthenticateSession::class])
            ->and($positions[StartSession::class])->toBeLessThan($positions[AuthenticateSession::class]);

        $response->assertStatus(401);

        session()->invalidate();
        Auth::forgetGuards();

        $this->withSession($deviceSessionData)
            ->getJson('/user/confirmed-password-status')
            ->assertOk();

        session()->invalidate();
        Auth::forgetGuards();

        $timestamp = (int) now()->timestamp;
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => $timestamp])
            ->putJson('/user/password', [
                'current_password' => 'Password123456',
                'password' => 'NewPassword123',
                'password_confirmation' => 'NewPassword123',
            ])->assertOk();

        session()->invalidate();
        Auth::forgetGuards();

        $this->withSession($deviceSessionData)
            ->getJson('/user/confirmed-password-status')
            ->assertStatus(401);
    } finally {
        config()->set('session.driver', $originalDriver);
        app('session')->setDefaultDriver($originalDriver);
    }
})->with(['array', 'file', 'cookie']);

it('invalidates other sessions after password reset on any session driver', function (string $driver) {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    config()->set('session.driver', $driver);
    app('session')->setDefaultDriver($driver);

    try {
        $user = HostUser::factory()->create([
            'email' => "reset_{$driver}@example.com",
            'password' => Hash::make('Password123456'),
        ]);

        $this->postJson('/login', [
            'login_identifier' => "reset_{$driver}@example.com",
            'password' => 'Password123456',
        ])->assertOk();

        $deviceSessionData = session()->all();

        expect($deviceSessionData)->toHaveKey('password_hash_web');

        session()->invalidate();
        Auth::forgetGuards();

        $tamperedSessionData = array_merge($deviceSessionData, ['password_hash_web' => 'tampered']);
        $response = $this->withSession($tamperedSessionData)
            ->getJson('/user/confirmed-password-status');

        $webMiddleware = app('router')->getMiddlewareGroups()['web'] ?? [];
        $occurrences = count(array_keys($webMiddleware, AuthenticateSession::class, true));
        expect($occurrences)->toBe(1);

        $route = app('router')->getRoutes()->getByName('password.confirmation') ?? throw new RuntimeException('Route [password.confirmation] not found.');
        $stack = app('router')->gatherRouteMiddleware($route);
        $positions = array_flip($stack);
        expect($positions)->toHaveKeys([StartSession::class, AuthenticateSession::class])
            ->and($positions[StartSession::class])->toBeLessThan($positions[AuthenticateSession::class]);

        $response->assertStatus(401);

        session()->invalidate();
        Auth::forgetGuards();

        $this->withSession($deviceSessionData)
            ->getJson('/user/confirmed-password-status')
            ->assertOk();

        session()->invalidate();
        Auth::forgetGuards();

        $token = Password::createToken($user);
        $this->postJson('/reset-password', [
            'token' => $token,
            'email' => "reset_{$driver}@example.com",
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertOk();

        session()->invalidate();
        Auth::forgetGuards();

        $this->withSession($deviceSessionData)
            ->getJson('/user/confirmed-password-status')
            ->assertStatus(401);
    } finally {
        config()->set('session.driver', $originalDriver);
        app('session')->setDefaultDriver($originalDriver);
    }
})->with(['array', 'file', 'cookie']);
