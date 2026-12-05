<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Studeo\Identity\Actions\AuthenticateUserAction;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Support\PasswordConfirmation;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

it('locks out a login after repeated failed attempts and fires the lockout event', function () {
    /** @var TestCase $this */
    Event::fake([Lockout::class]);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/login', [
            'login_identifier' => 'lockout@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(422);
    }

    Event::assertNotDispatched(Lockout::class);

    $this->postJson('/login', [
        'login_identifier' => 'lockout@example.com',
        'password' => 'wrong-password',
    ]);

    Event::assertDispatched(Lockout::class);
});

it('returns an identical authentication failure message for an unknown user and an incorrect password', function () {
    /** @var TestCase $this */
    HostUser::factory()->create([
        'email' => 'known@example.com',
        'password' => Hash::make('CorrectPassword123'),
    ]);

    $wrongPasswordResponse = $this->postJson('/login', [
        'login_identifier' => 'known@example.com',
        'password' => 'WrongPassword123',
    ]);

    $unknownUserResponse = $this->postJson('/login', [
        'login_identifier' => 'unknown@example.com',
        'password' => 'WrongPassword123',
    ]);

    expect($wrongPasswordResponse->status())->toBe(422)
        ->and($unknownUserResponse->status())->toBe(422)
        ->and($wrongPasswordResponse->json('errors.login_identifier'))->not->toBeNull()
        ->and($wrongPasswordResponse->json('errors.login_identifier'))->toBe($unknownUserResponse->json('errors.login_identifier'));
});

it('executes a dummy hash verification when authenticating an unknown user', function () {
    $action = app(AuthenticateUserAction::class);

    // The first unknown login makes the cached dummy hash with the real hasher.
    $action('warmup@example.com', 'password123');

    Hash::spy();

    expect($action('unknown@example.com', 'password123'))->toBeNull()
        ->and($action('unknown_username', 'password123'))->toBeNull();

    /** @phpstan-ignore staticMethod.notFound */
    Hash::shouldHaveReceived('check')->twice();
    /** @phpstan-ignore staticMethod.notFound */
    Hash::shouldNotHaveReceived('make');
});

it('ensures every credential route has a rate limiter attached', function () {
    $routes = app('router')->getRoutes();
    $twoFactorLimiter = (string) config('identity.limiters.two_factor');
    $sensitiveLimiter = (string) config('identity.limiters.sensitive');
    $limitedRouteNames = [
        'login.store' => (string) config('identity.limiters.login'),
        'register.store' => (string) config('identity.limiters.register'),
        'password.confirm.store' => (string) config('identity.limiters.password_confirm'),
        'password.email' => (string) config('identity.limiters.password_reset'),
        'password.update' => (string) config('identity.limiters.password_reset'),
        'user-password.update' => (string) config('identity.limiters.password_change'),
        'user-profile-information.update' => (string) config('identity.limiters.account_update'),
        'verification.verify' => (string) config('identity.limiters.verification'),
        'verification.send' => (string) config('identity.limiters.verification'),
        'two-factor.login.store' => $twoFactorLimiter,
        'two-factor.confirm' => $twoFactorLimiter,
        'two-factor.enable' => $sensitiveLimiter,
        'two-factor.disable' => $sensitiveLimiter,
        'two-factor.qr-code' => $sensitiveLimiter,
        'two-factor.secret-key' => $sensitiveLimiter,
        'two-factor.recovery-codes' => $sensitiveLimiter,
        'two-factor.regenerate-recovery-codes' => $sensitiveLimiter,
        'passkey.login-options' => (string) config('identity.limiters.passkeys'),
        'passkey.login' => (string) config('identity.limiters.passkeys'),
        'passkey.confirm-options' => (string) config('identity.limiters.passkeys'),
        'passkey.confirm' => (string) config('identity.limiters.passkeys'),
        'passkey.registration-options' => (string) config('identity.limiters.passkeys'),
        'passkey.store' => (string) config('identity.limiters.passkeys'),
        'passkey.destroy' => $sensitiveLimiter,
        'identity.profile.show' => (string) config('identity.limiters.account_update'),
        'identity.profile.update' => (string) config('identity.limiters.account_update'),
        'identity.profile.avatar.update' => (string) config('identity.limiters.account_update'),
        'identity.profile.avatar.destroy' => (string) config('identity.limiters.account_update'),
        'identity.username.update' => (string) config('identity.limiters.username_change'),
        'identity.sessions.index' => (string) config('identity.limiters.account_update'),
        'identity.passkeys.index' => (string) config('identity.limiters.account_update'),
        'identity.sessions.destroy-others' => $sensitiveLimiter,
        'identity.account.destroy' => $sensitiveLimiter,
        'identity.email-change.confirm' => (string) config('identity.limiters.verification'),
        'identity.email-change.cancel' => (string) config('identity.limiters.verification'),
        'identity.email-change.destroy' => $sensitiveLimiter,
        'identity.admin.users.store' => (string) config('identity.limiters.admin'),
        'identity.admin.users.index' => (string) config('identity.limiters.admin'),
        'identity.admin.users.invitation.resend' => (string) config('identity.limiters.admin'),
        'identity.admin.users.suspend' => (string) config('identity.limiters.admin'),
        'identity.admin.users.reinstate' => (string) config('identity.limiters.admin'),
        'identity.admin.users.destroy' => (string) config('identity.limiters.admin'),
        'identity.owner.handover' => (string) config('identity.limiters.admin'),
        'identity.admin.roles.index' => (string) config('identity.limiters.admin'),
        'identity.admin.roles.show' => (string) config('identity.limiters.admin'),
        'identity.admin.abilities.index' => (string) config('identity.limiters.admin'),
        'identity.admin.roles.store' => (string) config('identity.limiters.admin'),
        'identity.admin.roles.update' => (string) config('identity.limiters.admin'),
        'identity.admin.roles.destroy' => (string) config('identity.limiters.admin'),
        'identity.admin.roles.abilities.sync' => (string) config('identity.limiters.admin'),
        'identity.users.roles.assign' => (string) config('identity.limiters.admin'),
        'identity.users.roles.revoke' => (string) config('identity.limiters.admin'),
        'identity.assignable-roles.index' => (string) config('identity.limiters.admin'),
    ];

    $confirmationProtectedRoutes = [
        'user-password.update',
        'user-profile-information.update',
        'identity.username.update',
        'identity.sessions.destroy-others',
        'identity.account.destroy',
        'identity.email-change.destroy',
        'two-factor.confirm',
        'two-factor.enable',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        'identity.admin.users.store',
        'identity.admin.users.invitation.resend',
        'identity.admin.users.suspend',
        'identity.admin.users.reinstate',
        'identity.admin.users.destroy',
        'identity.owner.handover',
        'identity.admin.roles.store',
        'identity.admin.roles.update',
        'identity.admin.roles.destroy',
        'identity.admin.roles.abilities.sync',
        'identity.users.roles.assign',
        'identity.users.roles.revoke',
    ];

    $expectedConfirmationMiddleware = app(PasswordConfirmation::class)->middleware();

    expect($limitedRouteNames)->not->toBeEmpty();

    foreach ($limitedRouteNames as $name => $limiterName) {
        $route = $routes->getByName($name);
        expect($route)->not->toBeNull("Route [{$name}] must exist");
        assert($route instanceof Route);

        $middleware = $route->gatherMiddleware();
        $throttleMiddleware = collect($middleware)->first(
            fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')
        );

        expect($throttleMiddleware)->toBe("throttle:{$limiterName}")
            ->and(RateLimiter::limiter($limiterName))->not->toBeNull();

        if (in_array($name, $confirmationProtectedRoutes, true)) {
            expect($middleware)->toContain(str_starts_with($route->uri(), ApiPath::uri('')) ? app(ApiRoutes::class)->confirmation() : $expectedConfirmationMiddleware);
        }
    }
});

it('answers 429 when login attempts pass the configured limit', function () {
    /** @var TestCase $this */
    config()->set('identity.rate_limits.login', [
        'attempts' => 2,
        'decay_seconds' => 60,
    ]);

    $this->postJson('/login', [
        'login_identifier' => 'rate-limit@example.com',
        'password' => 'wrong',
    ])->assertStatus(422);

    $this->postJson('/login', [
        'login_identifier' => 'rate-limit@example.com',
        'password' => 'wrong',
    ])->assertStatus(422);

    $this->postJson('/login', [
        'login_identifier' => 'rate-limit@example.com',
        'password' => 'wrong',
    ])->assertStatus(429);
});

it('refuses to register the credential routes when a limiter name is missing', function () {
    $original = config('identity.limiters.login');
    config()->set('identity.limiters.login', '');

    try {
        expect(fn () => require dirname(__DIR__, 2).'/routes/identity.php')
            ->toThrow(RuntimeException::class, 'identity.limiters.login');
    } finally {
        config()->set('identity.limiters.login', $original);
    }
});

it('registers each credential route exactly once', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes());

    $credentialRoutes = [
        ['POST',   'login'],
        ['POST',   'logout'],
        ['POST',   'register'],
        ['POST',   'user/confirm-password'],
        ['GET',    'user/confirmed-password-status'],
        ['POST',   'forgot-password'],
        ['POST',   'reset-password'],
        ['PUT',    'user/password'],
        ['PUT',    'user/profile-information'],
        ['GET',    'email/verify/{id}/{hash}'],
        ['POST',   'email/verification-notification'],
        ['POST',   'two-factor-challenge'],
        ['POST',   'user/two-factor-authentication'],
        ['POST',   'user/confirmed-two-factor-authentication'],
        ['DELETE', 'user/two-factor-authentication'],
        ['GET',    'user/two-factor-qr-code'],
        ['GET',    'user/two-factor-secret-key'],
        ['GET',    'user/two-factor-recovery-codes'],
        ['POST',   'user/two-factor-recovery-codes'],
        ['GET',    'passkeys/login/options'],
        ['POST',   'passkeys/login'],
        ['GET',    'passkeys/confirm/options'],
        ['POST',   'passkeys/confirm'],
        ['GET',    'user/passkeys/options'],
        ['POST',   'user/passkeys'],
        ['DELETE', 'user/passkeys/{passkey}'],
        ['POST',   ApiPath::uri('identity/admin/users')],
        ['POST',   ApiPath::uri('identity/admin/users/{user}/invitation')],
        ['POST',   ApiPath::uri('identity/admin/users/{user}/suspension')],
        ['POST',   ApiPath::uri('identity/admin/users/{user}/reinstatement')],
        ['DELETE', ApiPath::uri('identity/admin/users/{user}')],
        ['POST',   ApiPath::uri('identity/owner/handover')],
        ['GET',    ApiPath::uri('identity/admin/roles')],
        ['GET',    ApiPath::uri('identity/admin/roles/{role}')],
        ['GET',    ApiPath::uri('identity/admin/abilities')],
        ['POST',   ApiPath::uri('identity/admin/roles')],
        ['PATCH',  ApiPath::uri('identity/admin/roles/{role}')],
        ['DELETE', ApiPath::uri('identity/admin/roles/{role}')],
        ['PUT',    ApiPath::uri('identity/admin/roles/{role}/abilities')],
        ['PUT',    ApiPath::uri('identity/users/{user}/roles/{role}')],
        ['DELETE', ApiPath::uri('identity/users/{user}/roles/{role}')],
        ['GET',    ApiPath::uri('identity/assignable-roles')],
        ['GET',    ApiPath::uri('identity/passkeys')],
        ['GET',    ApiPath::uri('identity/profile')],
        ['PATCH',  ApiPath::uri('identity/profile')],
        ['PUT',    ApiPath::uri('identity/username')],
        ['GET',    ApiPath::uri('identity/sessions')],
        ['POST',   ApiPath::uri('identity/sessions/logout-others')],
        ['DELETE', ApiPath::uri('identity/account')],
    ];

    foreach ($credentialRoutes as [$method, $path]) {
        $matching = $routes->filter(
            fn ($r) => $r instanceof Route
                && $r->uri() === $path
                && in_array($method, $r->methods(), true)
        );

        expect($matching)->toHaveCount(1, "Route [{$method} {$path}] must be registered exactly once.");
        $route = $matching->first();
        assert($route instanceof Route);
        expect($route->methods())->toContain($method);
    }
});

it('builds every named limiter from its configured attempts and decay', function (string $limiterLogical) {
    $attemptsMap = [
        'login' => 11,
        'register' => 12,
        'password_confirm' => 13,
        'password_reset' => 14,
        'password_change' => 15,
        'account_update' => 16,
        'verification' => 17,
        'two_factor' => 18,
        'sensitive' => 19,
        'passkeys' => 20,
        'admin' => 31,
        'username_change' => 33,
    ];
    $decayMap = [
        'login' => 21,
        'register' => 22,
        'password_confirm' => 23,
        'password_reset' => 24,
        'password_change' => 25,
        'account_update' => 26,
        'verification' => 27,
        'two_factor' => 28,
        'sensitive' => 29,
        'passkeys' => 30,
        'admin' => 32,
        'username_change' => 34,
    ];

    $attempts = $attemptsMap[$limiterLogical];
    $decay = $decayMap[$limiterLogical];

    config()->set("identity.rate_limits.{$limiterLogical}", [
        'attempts' => $attempts,
        'decay_seconds' => $decay,
    ]);

    $name = (string) config("identity.limiters.{$limiterLogical}");
    $limiter = RateLimiter::limiter($name);
    expect($limiter)->not->toBeNull();
    assert(is_callable($limiter));

    $request = Request::create('/test-limit', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
    $limit = $limiter($request);

    assert($limit instanceof Limit);
    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe($attempts)
        ->and($limit->decaySeconds)->toBe($decay);
})->with([
    'login',
    'register',
    'password_confirm',
    'password_reset',
    'password_change',
    'account_update',
    'verification',
    'two_factor',
    'sensitive',
    'passkeys',
    'admin',
    'username_change',
]);
