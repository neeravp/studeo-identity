<?php

declare(strict_types=1);

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\NotPwnedVerifier;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

const RECHECK_PASSWORD = 'ValidPassword123';

/**
 * @param  array<string, mixed>  $profile
 */
function recheckAccount(array $profile = ['password_unchecked_at' => '2026-11-01 10:00:00'], bool $withProfile = true): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['password' => Hash::make(RECHECK_PASSWORD)]);

    if ($withProfile) {
        UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => 'recheck_'.$user->getKey(), ...$profile]);
    }

    return $user;
}

function recheckServiceBreached(): void
{
    config()->set('identity.password.uncompromised', true);
    Http::fake(fn () => Http::response(substr(strtoupper(sha1(RECHECK_PASSWORD)), 5).':12'));
}

function recheckServiceClean(): void
{
    config()->set('identity.password.uncompromised', true);
    Http::fake(fn () => Http::response('0000000000000000000000000000000000A:1'));
}

function recheckServiceDown(): void
{
    config()->set('identity.password.uncompromised', true);
    Http::fake(fn () => Http::response('', 500));
}

function recheckProfile(HostUser $user): UserProfile
{
    return UserProfile::query()->forUser($user)->firstOrFail();
}

it('marks a change as required when the re-check finds the password breached and still signs the user in', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceBreached();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    $profile = recheckProfile($user);
    expect($profile->password_change_required_at)->not->toBeNull()
        ->and($profile->password_unchecked_at)->toBeNull();
});

it('clears the unchecked mark when the re-check answers clean', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceClean();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    $profile = recheckProfile($user);
    expect($profile->password_unchecked_at)->toBeNull()
        ->and($profile->password_change_required_at)->toBeNull();
});

it('leaves the account as it was and still signs the user in when the service is still down', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceDown();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    $profile = recheckProfile($user);
    expect($profile->password_unchecked_at)->not->toBeNull()
        ->and($profile->password_change_required_at)->toBeNull();
});

it('asks an unanswering service once for a sign-in although Fortify asks for the credentials twice', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceDown();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    Http::assertSentCount(1);
});

it('asks a service that answers once for a sign-in', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceClean();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    Http::assertSentCount(1);
});

it('signs in a user by username and re-checks the same way', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceBreached();

    $this->postJson('/login', ['login_identifier' => recheckProfile($user)->username, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    expect(recheckProfile($user)->password_change_required_at)->not->toBeNull();
});

it('counts a password as breached only above the configured threshold', function (int $threshold, bool $breached) {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceBreached();
    config()->set('identity.password.uncompromised_threshold', $threshold);

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    expect(recheckProfile($user)->password_change_required_at !== null)->toBe($breached);
})->with([
    'seen more often than the threshold' => [11, true],
    'seen as often as the threshold' => [12, false],
]);

it('asks the service nothing for an account that has no unchecked mark', function (bool $withProfile) {
    /** @var TestCase $this */
    $user = recheckAccount([], $withProfile);
    recheckServiceBreached();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    Http::assertNothingSent();

    if ($withProfile) {
        expect(recheckProfile($user)->password_change_required_at)->toBeNull();
    }
})->with(['with a profile' => [true], 'without a profile' => [false]]);

it('asks the service nothing when the breach check is switched off', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceBreached();
    config()->set('identity.password.uncompromised', false);

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])->assertSuccessful();

    Http::assertNothingSent();
    expect(recheckProfile($user)->password_unchecked_at)->not->toBeNull();
});

it('asks the service nothing when the password is wrong', function () {
    /** @var TestCase $this */
    $user = recheckAccount();
    recheckServiceBreached();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => 'WrongPassword123'])->assertStatus(422);

    Http::assertNothingSent();
    expect(recheckProfile($user)->password_unchecked_at)->not->toBeNull();
});

it('asks the service nothing for a suspended account', function () {
    /** @var TestCase $this */
    $user = recheckAccount(['password_unchecked_at' => '2026-11-01 10:00:00', 'suspended_at' => '2026-11-02 10:00:00']);
    recheckServiceBreached();

    $this->postJson('/login', ['login_identifier' => $user->email, 'password' => RECHECK_PASSWORD])
        ->assertUnprocessable()
        ->assertJsonPath('errors.login_identifier.0', 'Your account is suspended.');

    Http::assertNothingSent();
    expect(recheckProfile($user)->password_change_required_at)->toBeNull();
});

it('gives the verifier the request timeout of the configuration', function (?int $configured, int $expected) {
    if ($configured !== null) {
        config()->set('identity.password.uncompromised_timeout', $configured);
    }

    app()->forgetInstance(UncompromisedVerifier::class);

    $timeout = (new ReflectionProperty(NotPwnedVerifier::class, 'timeout'))->getValue(app(UncompromisedVerifier::class));

    expect($timeout)->toBe($expected);
})->with([
    'the default' => [null, 3],
    'a value set by the host' => [7, 7],
]);
