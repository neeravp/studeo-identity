<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

function twoFactorSetupUser(bool $confirmed): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $codes = json_encode(array_map(fn () => RecoveryCode::generate(), range(1, 8)));

    DB::table('users')->where('id', $user->getKey())->update([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey(16)),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt($codes),
        'two_factor_confirmed_at' => $confirmed ? now() : null,
    ]);

    return $user->refresh();
}

it('gives the QR code and the secret key while the secret is not confirmed', function () {
    /** @var TestCase $this */
    $user = twoFactorSetupUser(confirmed: false);
    $session = ['auth.password_confirmed_at' => (int) now()->timestamp];

    $this->actingAs($user)->withSession($session)->getJson('/user/two-factor-qr-code')
        ->assertOk()->assertJsonStructure(['svg', 'url']);
    $this->actingAs($user)->withSession($session)->getJson('/user/two-factor-secret-key')
        ->assertOk()->assertJsonStructure(['secretKey']);
});

it('gives no QR code and answers 404 for the secret key once the secret is confirmed', function () {
    /** @var TestCase $this */
    $user = twoFactorSetupUser(confirmed: true);
    $session = ['auth.password_confirmed_at' => (int) now()->timestamp];

    $this->actingAs($user)->withSession($session)->getJson('/user/two-factor-qr-code')
        ->assertOk()->assertExactJson([]);
    $this->actingAs($user)->withSession($session)->getJson('/user/two-factor-secret-key')
        ->assertNotFound()->assertJsonPath('message', 'The secret key is not shown again once two-factor authentication is confirmed.');
});

it('still gives the recovery codes of a confirmed secret', function () {
    /** @var TestCase $this */
    $user = twoFactorSetupUser(confirmed: true);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->getJson('/user/two-factor-recovery-codes')
        ->assertOk()->assertJsonCount(8);
});

it('answers an empty list of recovery codes for a user without a secret', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->getJson('/user/two-factor-recovery-codes')
        ->assertOk()->assertExactJson([]);
});
