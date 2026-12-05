<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Passkeys\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Studeo\Identity\Support\CredentialRateLimiters;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\SoftwareAuthenticator;
use Studeo\Identity\Tests\TestCase;

it('registers a passkey for an authenticated user with valid WebAuthn credentials', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    $options = $optionsResponse->json('options');
    $credential = $authenticator->register($options);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/user/passkeys', [
            'name' => 'My MacBook',
            'credential' => $credential,
        ])
        ->assertOk()
        ->assertJson([
            'status' => 'passkey-registered',
            'name' => 'My MacBook',
        ]);

    expect($response->json('id'))->not->toBeNull();

    $passkey = $user->passkeys()->where('credential_id', $authenticator->credentialId())->first();
    expect($passkey)->not->toBeNull();
    assert($passkey instanceof Passkey);
    expect($passkey->name)->toBe('My MacBook');
});

it('refuses an invalid passkey credential during registration', function (string $scenario) {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    if ($scenario === 'wrong challenge') {
        $optionsResponse = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->getJson('/user/passkeys/options')
            ->assertOk();

        $options = $optionsResponse->json('options');
        $options['challenge'] = Base64UrlSafe::encodeUnpadded(random_bytes(32));
        $credential = $authenticator->register($options);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson('/user/passkeys', [
                'name' => 'My Key',
                'credential' => $credential,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
    } else {
        $fakeOptions = [
            'challenge' => Base64UrlSafe::encodeUnpadded(random_bytes(32)),
            'rp' => ['id' => 'localhost'],
            'user' => ['id' => Base64UrlSafe::encodeUnpadded((string) $user->getKey())],
        ];
        $credential = $authenticator->register($fakeOptions);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson('/user/passkeys', [
                'name' => 'My Key',
                'credential' => $credential,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential']);
    }

    expect($user->passkeys()->count())->toBe(0);
})->with(['wrong challenge', 'no options requested']);

it('authenticates a user using a registered passkey', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    $credential = $authenticator->register($optionsResponse->json('options'));

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/user/passkeys', [
            'name' => 'My Key',
            'credential' => $credential,
        ])
        ->assertOk();

    $this->postJson('/logout');
    $this->flushSession();
    Auth::forgetGuards();

    $loginOptionsResponse = $this->getJson('/passkeys/login/options')
        ->assertOk();

    $assertion = $authenticator->assert($loginOptionsResponse->json('options'));

    $this->postJson('/passkeys/login', ['credential' => $assertion])
        ->assertOk()
        ->assertJsonStructure(['redirect']);

    $this->getJson('/user/confirmed-password-status')
        ->assertOk();

    $passkey = $user->passkeys()->where('credential_id', $authenticator->credentialId())->first();
    expect($passkey)->not->toBeNull();
    assert($passkey instanceof Passkey);
    expect($passkey->last_used_at)->not->toBeNull();
});

it('confirms an action using a registered passkey satisfying password confirmation', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $authenticator = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    $credential = $authenticator->register($optionsResponse->json('options'));

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/user/passkeys', [
            'name' => 'My Key',
            'credential' => $credential,
        ])
        ->assertOk();

    $this->flushSession();
    Auth::forgetGuards();

    $this->actingAs($user)
        ->getJson('/user/two-factor-qr-code')
        ->assertStatus(423);

    $confirmOptionsResponse = $this->actingAs($user)
        ->getJson('/passkeys/confirm/options')
        ->assertOk();

    $assertion = $authenticator->assert($confirmOptionsResponse->json('options'));

    $this->actingAs($user)
        ->postJson('/passkeys/confirm', ['credential' => $assertion])
        ->assertOk()
        ->assertJsonStructure(['redirect']);

    $this->actingAs($user)
        ->getJson('/user/two-factor-qr-code')
        ->assertOk();
});

it('answers a passkey sign-in with a bad signature exactly as it answers an unknown passkey', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $authenticatorA = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    $credentialA = $authenticatorA->register($optionsResponse->json('options'));

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/user/passkeys', [
            'name' => 'Passkey A',
            'credential' => $credentialA,
        ])
        ->assertOk();

    $this->postJson('/logout');
    $this->flushSession();
    Auth::forgetGuards();

    // Attempt 1: corrupted signature for authenticator A
    $firstOptions = $this->getJson('/passkeys/login/options')->assertOk();
    $corruptAssertion = $authenticatorA->assert($firstOptions->json('options'), corruptSignature: true);
    $firstResponse = $this->postJson('/passkeys/login', ['credential' => $corruptAssertion])
        ->assertStatus(422);

    // Attempt 2: unknown authenticator B (never registered with application)
    $authenticatorB = new SoftwareAuthenticator;
    $fakeOptions = [
        'challenge' => Base64UrlSafe::encodeUnpadded(random_bytes(32)),
        'rp' => ['id' => 'localhost'],
        'user' => ['id' => Base64UrlSafe::encodeUnpadded((string) $user->getKey())],
    ];
    $authenticatorB->register($fakeOptions);

    $secondOptions = $this->getJson('/passkeys/login/options')->assertOk();
    $unknownAssertion = $authenticatorB->assert($secondOptions->json('options'));
    $secondResponse = $this->postJson('/passkeys/login', ['credential' => $unknownAssertion])
        ->assertStatus(422);

    expect($firstResponse->json())->toBe($secondResponse->json());

    $this->getJson('/user/confirmed-password-status')
        ->assertStatus(401);
});

it('refuses a passkey confirmation made with a passkey of another user', function () {
    /** @var TestCase $this */
    $userA = HostUser::factory()->create();
    $userB = HostUser::factory()->create();
    $authenticatorB = new SoftwareAuthenticator;

    $optionsResponse = $this->actingAs($userB)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson('/user/passkeys/options')
        ->assertOk();

    $credentialB = $authenticatorB->register($optionsResponse->json('options'));

    $this->actingAs($userB)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson('/user/passkeys', [
            'name' => 'User B Key',
            'credential' => $credentialB,
        ])
        ->assertOk();

    $this->flushSession();
    Auth::forgetGuards();

    $confirmOptionsResponse = $this->actingAs($userA)
        ->getJson('/passkeys/confirm/options')
        ->assertOk();

    $assertionB = $authenticatorB->assert($confirmOptionsResponse->json('options'));

    $this->actingAs($userA)
        ->postJson('/passkeys/confirm', ['credential' => $assertionB])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['credential']);

    $this->actingAs($userA)
        ->getJson('/user/two-factor-qr-code')
        ->assertStatus(423);
});

it('deletes a registered passkey', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Key to Delete',
        'credential_id' => 'cred-to-delete-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson("/user/passkeys/{$passkey->getKey()}")
        ->assertOk()
        ->assertJson(['status' => 'passkey-deleted']);

    expect($user->passkeys()->count())->toBe(0);
});

it('forbids deleting a passkey that belongs to another user', function () {
    /** @var TestCase $this */
    $userA = HostUser::factory()->create();
    $userB = HostUser::factory()->create();

    $passkeyB = $userB->passkeys()->create([
        'name' => 'User B Key',
        'credential_id' => 'cred-b-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $this->actingAs($userA)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson("/user/passkeys/{$passkeyB->getKey()}")
        ->assertStatus(403);

    expect($userB->passkeys()->count())->toBe(1);
});

it('throttles passkey attempts to the configured limit', function () {
    /** @var TestCase $this */
    config()->set('identity.rate_limits.passkeys', [
        'attempts' => 2,
        'decay_seconds' => 60,
    ]);

    $this->getJson('/passkeys/login/options')->assertOk();
    $this->getJson('/passkeys/login/options')->assertOk();
    $this->getJson('/passkeys/login/options')->assertStatus(429);
});

it('requires recent confirmation to register or delete a passkey', function (string $action) {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();
    $timeout = (int) config('identity.confirmation_timeout');
    $sessionTimestamp = (int) now()->subSeconds($timeout + 60)->timestamp;

    $passkey = $user->passkeys()->create([
        'name' => 'Test Key',
        'credential_id' => 'cred-test-123',
        'credential' => ['type' => 'public-key'],
    ]);

    $session = ['auth.password_confirmed_at' => $sessionTimestamp];

    match ($action) {
        'registration options' => $this->actingAs($user)
            ->withSession($session)
            ->getJson('/user/passkeys/options')
            ->assertStatus(423),
        'store' => $this->actingAs($user)
            ->withSession($session)
            ->postJson('/user/passkeys', ['name' => 'New Key', 'credential' => []])
            ->assertStatus(423),
        'destroy' => $this->actingAs($user)
            ->withSession($session)
            ->deleteJson("/user/passkeys/{$passkey->getKey()}")
            ->assertStatus(423),
        default => throw new InvalidArgumentException("Unknown action [{$action}]."),
    };

    if ($action === 'destroy') {
        expect($user->passkeys()->count())->toBe(1);
    }
})->with(['registration options', 'store', 'destroy']);

it('keys the passkey limiter by the address', function () {
    $limiters = app(CredentialRateLimiters::class);
    $limiterName = $limiters->name('passkeys');
    $closure = RateLimiter::limiter($limiterName);
    expect($closure)->not->toBeNull();
    assert(is_callable($closure));

    $user = HostUser::factory()->create();

    $requestA = Request::create('/passkeys/login/options', 'GET', [], [], [], ['REMOTE_ADDR' => '192.168.1.1']);
    $requestA->setUserResolver(fn () => $user);
    $limitA = $closure($requestA);
    assert($limitA instanceof Limit);

    $requestB = Request::create('/passkeys/login/options', 'GET', [], [], [], ['REMOTE_ADDR' => '192.168.1.2']);
    $requestB->setUserResolver(fn () => $user);
    $limitB = $closure($requestB);
    assert($limitB instanceof Limit);

    expect($limitA->key)->toBe('192.168.1.1')
        ->and($limitB->key)->toBe('192.168.1.2');
});
