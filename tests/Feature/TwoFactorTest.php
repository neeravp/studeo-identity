<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Studeo\Identity\Exceptions\TwoFactorConfirmationRequiredException;
use Studeo\Identity\IdentityServiceProvider;
use Studeo\Identity\Support\CredentialRateLimiters;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

// ---------------------------------------------------------------------------
// Local helpers
// ---------------------------------------------------------------------------

/**
 * Build a user with an unconfirmed 2FA secret (no two_factor_confirmed_at).
 */
function userWithUnconfirmedSecret(): HostUser
{
    $user = HostUser::factory()->create();

    $provider = app(TwoFactorAuthenticationProvider::class);
    $secret = Fortify::currentEncrypter()->encrypt($provider->generateSecretKey(16));

    $codes = json_encode(
        array_map(
            fn () => RecoveryCode::generate(),
            range(1, 8)
        )
    );

    DB::table('users')
        ->where('id', $user->getKey())
        ->update([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt($codes),
        ]);

    $user->refresh();

    return $user;
}

/**
 * Build a user with a confirmed 2FA secret and 8 recovery codes.
 */
function userWithConfirmedSecret(): HostUser
{
    $user = userWithUnconfirmedSecret();

    DB::table('users')
        ->where('id', $user->getKey())
        ->update(['two_factor_confirmed_at' => now()]);

    $user->refresh();

    return $user;
}

/**
 * Read a plain column value from the users table for a given user key.
 */
function readUserColumn(HostUser $user, string $column): mixed
{
    return DB::table('users')->where('id', $user->getKey())->value($column);
}

/**
 * Start a two-factor challenge: log in and return the guard name.
 */
function initiateChallenge(TestCase $test, HostUser $user): void
{
    $test->postJson('/login', [
        'login_identifier' => $user->email,
        'password' => 'password',
    ])->assertJson(['two_factor' => true]);
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

it('generates a two-factor secret and recovery codes when enabling two-factor authentication', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $timestamp = (int) now()->timestamp;

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/two-factor-authentication')
        ->assertOk();

    $secret = readUserColumn($user, 'two_factor_secret');
    expect($secret)->not->toBeNull();

    $rawSecret = Fortify::currentEncrypter()->decrypt($secret);
    expect($rawSecret)->toBeString();
    expect($rawSecret)->not->toBeEmpty();

    $rawCodes = readUserColumn($user, 'two_factor_recovery_codes');
    expect($rawCodes)->not->toBeNull();

    $codes = json_decode(Fortify::currentEncrypter()->decrypt($rawCodes), true);
    expect($codes)->toBeArray()->toHaveCount(8);

    $confirmed = readUserColumn($user, 'two_factor_confirmed_at');
    expect($confirmed)->toBeNull();
});

it('formats two-factor qr code url using the configured application name as issuer', function () {
    /** @var TestCase $this */
    config()->set('app.name', 'My Test App');

    $user = HostUser::factory()->create();
    $timestamp = (int) now()->timestamp;

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/two-factor-authentication')
        ->assertOk();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->getJson('/user/two-factor-qr-code')
        ->assertOk();

    $url = $response->json('url');
    expect($url)->toStartWith('otpauth://totp/');

    $encoded = rawurlencode('My Test App');
    expect($url)->toContain('issuer='.$encoded);
    expect($url)->toContain(rawurlencode($user->email));
});

it('confirms two-factor authentication when provided a valid TOTP code', function () {
    /** @var TestCase $this */
    $user = userWithUnconfirmedSecret();
    $timestamp = (int) now()->timestamp;

    $rawSecret = Fortify::currentEncrypter()->decrypt(
        (string) readUserColumn($user, 'two_factor_secret')
    );
    $code = app(Google2FA::class)->getCurrentOtp($rawSecret);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/confirmed-two-factor-authentication', ['code' => $code])
        ->assertOk();

    $confirmed = readUserColumn($user, 'two_factor_confirmed_at');
    expect($confirmed)->not->toBeNull();
});

it('refuses to confirm two-factor authentication when provided an invalid code', function () {
    /** @var TestCase $this */
    $user = userWithUnconfirmedSecret();
    $timestamp = (int) now()->timestamp;

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['code']);

    $confirmed = readUserColumn($user, 'two_factor_confirmed_at');
    expect($confirmed)->toBeNull();
});

it('throttles two-factor confirmation attempts to the configured limit', function () {
    /** @var TestCase $this */
    config()->set('identity.rate_limits.two_factor', [
        'attempts' => 2,
        'decay_seconds' => 60,
    ]);

    $user = userWithUnconfirmedSecret();
    $timestamp = (int) now()->timestamp;

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])
        ->assertStatus(422);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])
        ->assertStatus(422);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/confirmed-two-factor-authentication', ['code' => '000000'])
        ->assertStatus(429);
});

it('prevents reuse of a previously verified TOTP code within the same time window', function () {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();

    $rawSecret = Fortify::currentEncrypter()->decrypt(
        (string) readUserColumn($user, 'two_factor_secret')
    );
    $code = app(Google2FA::class)->getCurrentOtp($rawSecret);

    // First challenge attempt: log in, then submit the code.
    initiateChallenge($this, $user);

    $this->postJson('/two-factor-challenge', ['code' => $code])
        ->assertNoContent();

    // End the session and start fresh as a guest (test-traps rule).
    $this->postJson('/logout');
    $this->flushSession();
    Auth::forgetGuards();

    // Second challenge attempt with the same code.
    initiateChallenge($this, $user);

    $this->postJson('/two-factor-challenge', ['code' => $code])
        ->assertStatus(422);
});

it('does not overwrite an existing confirmed two-factor secret upon repeated enablement calls', function () {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();
    $timestamp = (int) now()->timestamp;

    $secretBefore = readUserColumn($user, 'two_factor_secret');
    $codesBefore = readUserColumn($user, 'two_factor_recovery_codes');
    $confirmedBefore = readUserColumn($user, 'two_factor_confirmed_at');

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/two-factor-authentication')
        ->assertOk();

    expect(readUserColumn($user, 'two_factor_secret'))->toBe($secretBefore)
        ->and(readUserColumn($user, 'two_factor_recovery_codes'))->toBe($codesBefore)
        ->and(readUserColumn($user, 'two_factor_confirmed_at'))->toBe($confirmedBefore);
});

it('ignores the force field when the two-factor secret is already confirmed', function () {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();
    $timestamp = (int) now()->timestamp;

    $secretBefore = readUserColumn($user, 'two_factor_secret');
    $codesBefore = readUserColumn($user, 'two_factor_recovery_codes');
    $confirmedBefore = readUserColumn($user, 'two_factor_confirmed_at');

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/two-factor-authentication', ['force' => true])
        ->assertOk();

    expect(readUserColumn($user, 'two_factor_secret'))->toBe($secretBefore)
        ->and(readUserColumn($user, 'two_factor_recovery_codes'))->toBe($codesBefore)
        ->and(readUserColumn($user, 'two_factor_confirmed_at'))->toBe($confirmedBefore);
});

it('replaces an unconfirmed two-factor secret when the force field is sent', function () {
    /** @var TestCase $this */
    $user = userWithUnconfirmedSecret();
    $timestamp = (int) now()->timestamp;

    $secretBefore = readUserColumn($user, 'two_factor_secret');

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/two-factor-authentication', ['force' => true])
        ->assertOk();

    expect(readUserColumn($user, 'two_factor_secret'))->not->toBe($secretBefore);
    expect(readUserColumn($user, 'two_factor_confirmed_at'))->toBeNull();
});

it('stores recovery codes encrypted at rest in the database', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $timestamp = (int) now()->timestamp;

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->postJson('/user/two-factor-authentication')
        ->assertOk();

    // Recovery codes column must not be valid plain JSON containing recognisable codes.
    $rawCodes = (string) readUserColumn($user, 'two_factor_recovery_codes');
    expect($rawCodes)->not->toBeEmpty();

    $decoded = json_decode($rawCodes, true);
    // Must not decode to an array directly — it is encrypted.
    expect($decoded)->toBeNull();

    // Decrypting must yield 8 codes.
    $plainCodes = json_decode(Fortify::currentEncrypter()->decrypt($rawCodes), true);
    expect($plainCodes)->toBeArray()->toHaveCount(8);

    // The raw column must not contain any plain code.
    foreach ($plainCodes as $code) {
        expect($rawCodes)->not->toContain((string) $code);
    }
});

it('consumes and replaces a single-use recovery code during two-factor login', function () {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();

    $rawCodes = json_decode(
        Fortify::currentEncrypter()->decrypt(
            (string) readUserColumn($user, 'two_factor_recovery_codes')
        ),
        true
    );
    $recoveryCode = $rawCodes[0];

    initiateChallenge($this, $user);

    $this->postJson('/two-factor-challenge', ['recovery_code' => $recoveryCode])
        ->assertNoContent();

    // The used code must no longer be in the stored list.
    $codesAfter = json_decode(
        Fortify::currentEncrypter()->decrypt(
            (string) readUserColumn($user, 'two_factor_recovery_codes')
        ),
        true
    );
    expect($codesAfter)->toHaveCount(8);
    expect(in_array($recoveryCode, $codesAfter, true))->toBeFalse();

    // Log out and try again with the same code.
    $this->postJson('/logout');
    $this->flushSession();
    Auth::forgetGuards();

    initiateChallenge($this, $user);

    $this->postJson('/two-factor-challenge', ['recovery_code' => $recoveryCode])
        ->assertStatus(422);
});

it('throttles two-factor challenge attempts to the configured limit', function () {
    /** @var TestCase $this */
    config()->set('identity.rate_limits.two_factor', [
        'attempts' => 2,
        'decay_seconds' => 60,
    ]);

    $user = userWithConfirmedSecret();

    // Place a pending login in the session directly (Fact 10).
    $this->withSession(['login.id' => $user->getKey()])
        ->postJson('/two-factor-challenge', ['code' => '000000'])
        ->assertStatus(422);

    $this->withSession(['login.id' => $user->getKey()])
        ->postJson('/two-factor-challenge', ['code' => '000000'])
        ->assertStatus(422);

    $this->withSession(['login.id' => $user->getKey()])
        ->postJson('/two-factor-challenge', ['code' => '000000'])
        ->assertStatus(429);
});

it('requires recent confirmation to disable two-factor authentication', function (string $scenario) {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();

    $timeout = (int) config('identity.confirmation_timeout');
    // expired: older than identity timeout, younger than auth.password_timeout.
    $sessionTimestamp = match ($scenario) {
        'missing' => null,
        'expired' => (int) now()->subSeconds($timeout + 60)->timestamp,
        default => null,
    };

    $session = $sessionTimestamp !== null
        ? ['auth.password_confirmed_at' => $sessionTimestamp]
        : [];

    $response = $this->actingAs($user)
        ->withSession($session)
        ->deleteJson('/user/two-factor-authentication')
        ->assertStatus(423);

    expect(readUserColumn($user, 'two_factor_secret'))->not->toBeNull();
})->with(['missing', 'expired']);

it('requires recent confirmation to view or regenerate recovery codes', function (string $scenario) {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();

    // Capture codes before the attempt.
    $codesBefore = readUserColumn($user, 'two_factor_recovery_codes');

    if ($scenario === 'view') {
        $this->actingAs($user)
            ->withSession([])
            ->getJson('/user/two-factor-recovery-codes')
            ->assertStatus(423);

        expect(readUserColumn($user, 'two_factor_recovery_codes'))->toBe($codesBefore);
    } else {
        $this->actingAs($user)
            ->withSession([])
            ->postJson('/user/two-factor-recovery-codes')
            ->assertStatus(423);

        expect(readUserColumn($user, 'two_factor_recovery_codes'))->toBe($codesBefore);
    }
})->with(['view', 'regenerate']);

it('keys the two-factor limiter by the authenticated user, then the pending login, then the address', function () {
    $limiters = app(CredentialRateLimiters::class);
    $limiterName = $limiters->name('two_factor');
    $closure = RateLimiter::limiter($limiterName);
    expect($closure)->not->toBeNull();
    assert(is_callable($closure));

    $user = HostUser::factory()->create();
    $ip = '10.0.0.1';
    $loginId = $user->getKey() + 100;

    // Case 1: authenticated user.
    $authenticatedRequest = Request::create('/two-factor-challenge', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
    $authenticatedRequest->setUserResolver(fn () => $user);
    $limit1 = $closure($authenticatedRequest);
    assert($limit1 instanceof Limit);
    expect($limit1->key)->toBe((string) $user->getKey());

    // Case 2: pending login in session.
    $sessionRequest = Request::create('/two-factor-challenge', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
    $sessionStore = app('session.store');
    $sessionStore->put('login.id', $loginId);
    $sessionRequest->setLaravelSession($sessionStore);
    $limit2 = $closure($sessionRequest);
    assert($limit2 instanceof Limit);
    expect($limit2->key)->toBe((string) $loginId);

    // Case 3: no user, no session — falls back to IP.
    $guestRequest = Request::create('/two-factor-challenge', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
    $limit3 = $closure($guestRequest);
    assert($limit3 instanceof Limit);
    expect($limit3->key)->toBe($ip);
});

it('refuses to boot when two-factor authentication is enabled without the confirm option', function () {
    /** @var TestCase $this */
    $originalOption = config('fortify-options.two-factor-authentication');

    try {
        config()->set('fortify-options.two-factor-authentication', []);

        $app = $this->app ?? throw new RuntimeException('Application not initialised.');

        expect(fn () => (new IdentityServiceProvider($app))->boot())
            ->toThrow(
                TwoFactorConfirmationRequiredException::class,
                'confirm'
            );
    } finally {
        config()->set('fortify-options.two-factor-authentication', $originalOption);
    }
});

it('boots when two-factor authentication is disabled whatever the confirm option says', function () {
    /** @var TestCase $this */
    $originalFeatures = config('fortify.features');
    $originalOption = config('fortify-options.two-factor-authentication');

    try {
        $featuresWithoutTwoFactor = array_values(
            array_filter(
                (array) $originalFeatures,
                fn ($f) => $f !== Features::twoFactorAuthentication()
            )
        );

        config()->set('fortify.features', $featuresWithoutTwoFactor);
        config()->set('fortify-options.two-factor-authentication', []);

        $app = $this->app ?? throw new RuntimeException('Application not initialised.');

        expect(fn () => (new IdentityServiceProvider($app))->boot())
            ->not->toThrow(TwoFactorConfirmationRequiredException::class);
    } finally {
        config()->set('fortify.features', $originalFeatures);
        config()->set('fortify-options.two-factor-authentication', $originalOption);
    }
});

it('requires recent confirmation to enable, confirm or read the secret of two-factor authentication', function (string $method, string $path, array $payload, string $scenario) {
    /** @var TestCase $this */
    /** @var array<string, mixed> $payload */
    $user = userWithUnconfirmedSecret();
    $secretBefore = readUserColumn($user, 'two_factor_secret');

    $timeout = (int) config('identity.confirmation_timeout');
    $session = $scenario === 'expired'
        ? ['auth.password_confirmed_at' => (int) now()->subSeconds($timeout + 60)->timestamp]
        : [];

    $this->actingAs($user)
        ->withSession($session)
        ->json($method, $path, $payload)
        ->assertStatus(423);

    expect(readUserColumn($user, 'two_factor_secret'))->toBe($secretBefore)
        ->and(readUserColumn($user, 'two_factor_confirmed_at'))->toBeNull();
})->with([
    'two-factor.enable' => ['POST', '/user/two-factor-authentication', ['force' => true]],
    'two-factor.confirm' => ['POST', '/user/confirmed-two-factor-authentication', ['code' => '000000']],
    'two-factor.secret-key' => ['GET', '/user/two-factor-secret-key', []],
])->with(['missing', 'expired']);

it('answers an empty JSON body and clears the secret, the recovery codes and the confirmation when disabling two-factor authentication', function () {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->deleteJson('/user/two-factor-authentication');

    $response->assertOk();
    expect($response->getContent())->toBe('""')
        ->and(readUserColumn($user, 'two_factor_secret'))->toBeNull()
        ->and(readUserColumn($user, 'two_factor_recovery_codes'))->toBeNull()
        ->and(readUserColumn($user, 'two_factor_confirmed_at'))->toBeNull();
});

it('answers an empty JSON body and replaces the recovery codes when regenerating them', function () {
    /** @var TestCase $this */
    $user = userWithConfirmedSecret();
    $codesBefore = readUserColumn($user, 'two_factor_recovery_codes');

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->postJson('/user/two-factor-recovery-codes');

    $response->assertOk();
    $codesAfter = readUserColumn($user, 'two_factor_recovery_codes');
    expect($response->getContent())->toBe('""')
        ->and($codesAfter)->not->toBeNull()
        ->and($codesAfter)->not->toBe($codesBefore);

    $codes = json_decode(Fortify::currentEncrypter()->decrypt($codesAfter), true);
    expect($codes)->toBeArray()->toHaveCount(8);
});

it('answers 404 with a message for the secret key of an account without a secret', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->getJson('/user/two-factor-secret-key')
        ->assertStatus(404)
        ->assertJson(['message' => 'Two factor authentication has not been enabled.']);
});
