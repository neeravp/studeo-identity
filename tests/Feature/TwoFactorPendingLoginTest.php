<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.rate_limits.two_factor', ['attempts' => 100, 'decay_seconds' => 60]);
});

function pendingLoginUser(): HostUser
{
    $user = HostUser::factory()->create();

    $provider = app(TwoFactorAuthenticationProvider::class);
    $secret = Fortify::currentEncrypter()->encrypt($provider->generateSecretKey(16));
    $codes = json_encode(array_map(fn () => RecoveryCode::generate(), range(1, 8)));

    DB::table('users')
        ->where('id', $user->getKey())
        ->update([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt($codes),
            'two_factor_confirmed_at' => now(),
        ]);

    $user->refresh();

    return $user;
}

function pendingLoginStart(TestCase $test, HostUser $user): void
{
    $test->postJson('/login', [
        'login_identifier' => $user->email,
        'password' => 'password',
    ])->assertJson(['two_factor' => true]);
}

function pendingLoginCurrentCode(HostUser $user): string
{
    $secret = Fortify::currentEncrypter()->decrypt(
        (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_secret')
    );

    return app(Google2FA::class)->getCurrentOtp($secret);
}

function pendingLoginRecoveryCode(HostUser $user): string
{
    /** @var list<string> $codes */
    $codes = json_decode(Fortify::currentEncrypter()->decrypt(
        (string) DB::table('users')->where('id', $user->getKey())->value('two_factor_recovery_codes')
    ), true);

    return $codes[0];
}

it('has the configured defaults for a pending two-factor sign-in', function () {
    expect(config('identity.two_factor_challenge'))->toBe([
        'max_failed_codes' => 5,
        'lifetime_seconds' => 600,
    ]);
});

it('ends a pending sign-in after the configured number of wrong codes, so that a right code is then refused', function (string $field, string $wrong) {
    /** @var TestCase $this */
    config()->set('identity.two_factor_challenge.max_failed_codes', 3);
    $user = pendingLoginUser();
    pendingLoginStart($this, $user);

    $this->postJson('/two-factor-challenge', [$field => $wrong])->assertStatus(422);
    $this->postJson('/two-factor-challenge', [$field => $wrong])->assertStatus(422)->assertSessionHas('login.id');
    $this->postJson('/two-factor-challenge', [$field => $wrong])->assertStatus(422)->assertSessionMissing('login.id');

    $this->postJson('/two-factor-challenge', ['code' => pendingLoginCurrentCode($user)])->assertStatus(422);
    $this->assertGuest();
})->with([
    'a wrong code' => ['code', '000000'],
    'a wrong recovery code' => ['recovery_code', 'xxxxx-xxxxx'],
]);

it('counts the wrong codes again for a new pending sign-in', function () {
    /** @var TestCase $this */
    config()->set('identity.two_factor_challenge.max_failed_codes', 3);
    $user = pendingLoginUser();
    pendingLoginStart($this, $user);

    $this->postJson('/two-factor-challenge', ['code' => '000000'])->assertStatus(422);
    $this->postJson('/two-factor-challenge', ['code' => '000000'])->assertStatus(422);

    pendingLoginStart($this, $user);

    $this->postJson('/two-factor-challenge', ['code' => '000000'])->assertStatus(422);
    $this->postJson('/two-factor-challenge', ['code' => '000000'])->assertStatus(422);
    $this->postJson('/two-factor-challenge', ['code' => pendingLoginCurrentCode($user)])->assertNoContent();
});

it('ends a pending sign-in after the configured lifetime, so that a right code is then refused', function () {
    /** @var TestCase $this */
    $this->freezeTime();
    config()->set('identity.two_factor_challenge.lifetime_seconds', 600);
    $user = pendingLoginUser();
    pendingLoginStart($this, $user);
    $code = pendingLoginCurrentCode($user);

    $this->travel(601)->seconds();

    $this->postJson('/two-factor-challenge', ['code' => $code])->assertStatus(422);
    $this->assertGuest();
});

it('keeps a pending sign-in for the whole configured lifetime', function () {
    /** @var TestCase $this */
    $this->freezeTime();
    config()->set('identity.two_factor_challenge.lifetime_seconds', 600);
    $user = pendingLoginUser();
    pendingLoginStart($this, $user);
    $code = pendingLoginCurrentCode($user);

    $this->travel(600)->seconds();

    $this->postJson('/two-factor-challenge', ['code' => $code])->assertNoContent();
});

it('refuses a user who was suspended after the password step and leaves the recovery codes as they were', function (string $field) {
    /** @var TestCase $this */
    $user = pendingLoginUser();
    pendingLoginStart($this, $user);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'pending_user_'.$user->getKey(),
        'suspended_at' => now()->toDateTimeString(),
    ]);
    $codesBefore = DB::table('users')->where('id', $user->getKey())->value('two_factor_recovery_codes');
    $value = $field === 'code' ? pendingLoginCurrentCode($user) : pendingLoginRecoveryCode($user);

    $this->postJson('/two-factor-challenge', [$field => $value])->assertStatus(422);

    $this->assertGuest();
    expect(DB::table('users')->where('id', $user->getKey())->value('two_factor_recovery_codes'))->toBe($codesBefore);
})->with([
    'a right code' => ['code'],
    'a right recovery code' => ['recovery_code'],
]);
