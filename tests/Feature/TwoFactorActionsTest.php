<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Studeo\Identity\Actions\ConfirmTwoFactorAction;
use Studeo\Identity\Actions\DisableTwoFactorAction;
use Studeo\Identity\Actions\EnableTwoFactorAction;
use Studeo\Identity\Actions\RegenerateRecoveryCodesAction;
use Studeo\Identity\Actions\ShowTwoFactorAction;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

function twoFactorActionsUser(bool $secret = false, bool $confirmed = false): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($secret) {
        $codes = json_encode(array_map(fn () => RecoveryCode::generate(), range(1, 8)));

        DB::table('users')->where('id', $user->getKey())->update([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey(16)),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt($codes),
            'two_factor_confirmed_at' => $confirmed ? now() : null,
        ]);
        $user->refresh();
    }

    return $user;
}

function twoFactorActionsColumn(HostUser $user, string $column): mixed
{
    return DB::table('users')->where('id', $user->getKey())->value($column);
}

it('shows nothing of a user who has no secret', function () {
    $user = twoFactorActionsUser();

    $data = app(ShowTwoFactorAction::class)($user, $user);

    expect($data->enabled)->toBeFalse()
        ->and($data->confirmed)->toBeFalse()
        ->and($data->qrCodeSvg)->toBeNull()
        ->and($data->qrCodeUrl)->toBeNull()
        ->and($data->secretKey)->toBeNull()
        ->and($data->recoveryCodes)->toBe([]);
});

it('shows the QR code, the secret key and the recovery codes while the secret is not confirmed', function () {
    $user = twoFactorActionsUser(secret: true);

    $data = app(ShowTwoFactorAction::class)($user, $user);
    $secret = Fortify::currentEncrypter()->decrypt((string) twoFactorActionsColumn($user, 'two_factor_secret'));

    expect($data->enabled)->toBeTrue()
        ->and($data->confirmed)->toBeFalse()
        ->and($data->qrCodeSvg)->toStartWith('<svg')
        ->and($data->qrCodeUrl)->toStartWith('otpauth://totp/')
        ->and($data->secretKey)->toBe($secret)
        ->and($data->recoveryCodes)->toHaveCount(8);
});

it('does not give the secret key or the QR code again once the secret is confirmed, but still the recovery codes', function () {
    $user = twoFactorActionsUser(secret: true, confirmed: true);

    $data = app(ShowTwoFactorAction::class)($user, $user);

    expect($data->enabled)->toBeTrue()
        ->and($data->confirmed)->toBeTrue()
        ->and($data->qrCodeSvg)->toBeNull()
        ->and($data->qrCodeUrl)->toBeNull()
        ->and($data->secretKey)->toBeNull()
        ->and($data->recoveryCodes)->toHaveCount(8);
});

it('answers the data in the snake case of the other output classes', function () {
    $user = twoFactorActionsUser(secret: true);

    expect(array_keys(app(ShowTwoFactorAction::class)($user, $user)->toArray()))
        ->toBe(['enabled', 'confirmed', 'qr_code_svg', 'qr_code_url', 'secret_key', 'recovery_codes']);
});

it('enables two-factor authentication with a secret and eight recovery codes that are not confirmed', function () {
    $user = twoFactorActionsUser();

    app(EnableTwoFactorAction::class)($user, $user);

    expect(twoFactorActionsColumn($user, 'two_factor_secret'))->not->toBeNull()
        ->and(twoFactorActionsColumn($user, 'two_factor_confirmed_at'))->toBeNull()
        ->and(json_decode(Fortify::currentEncrypter()->decrypt((string) twoFactorActionsColumn($user, 'two_factor_recovery_codes')), true))->toHaveCount(8);
});

it('replaces an unconfirmed secret when forced and never replaces a confirmed one', function () {
    $unconfirmed = twoFactorActionsUser(secret: true);
    $before = twoFactorActionsColumn($unconfirmed, 'two_factor_secret');

    app(EnableTwoFactorAction::class)($unconfirmed, $unconfirmed, true);

    expect(twoFactorActionsColumn($unconfirmed, 'two_factor_secret'))->not->toBe($before);

    $confirmed = twoFactorActionsUser(secret: true, confirmed: true);
    $kept = twoFactorActionsColumn($confirmed, 'two_factor_secret');

    app(EnableTwoFactorAction::class)($confirmed, $confirmed, true);

    expect(twoFactorActionsColumn($confirmed, 'two_factor_secret'))->toBe($kept);
});

it('starts the confirmation again when a new set-up is made', function () {
    $user = twoFactorActionsUser();
    session()->put('two_factor_confirming_at', 123);
    request()->setLaravelSession(session()->driver());

    app(EnableTwoFactorAction::class)($user, $user);

    expect(session()->has('two_factor_confirming_at'))->toBeFalse();
});

it('confirms the secret with a valid code', function () {
    $user = twoFactorActionsUser(secret: true);
    $secret = Fortify::currentEncrypter()->decrypt((string) twoFactorActionsColumn($user, 'two_factor_secret'));

    app(ConfirmTwoFactorAction::class)($user, $user, app(Google2FA::class)->getCurrentOtp($secret));

    expect(twoFactorActionsColumn($user, 'two_factor_confirmed_at'))->not->toBeNull();
});

it('refuses a wrong code with an error under code in the bag of Fortify and confirms nothing', function () {
    /** @var TestCase $this */
    $user = twoFactorActionsUser(secret: true);

    try {
        app(ConfirmTwoFactorAction::class)($user, $user, '000000');
    } catch (ValidationException $exception) {
        expect($exception->errorBag)->toBe('confirmTwoFactorAuthentication')
            ->and($exception->errors())->toHaveKey('code')
            ->and(twoFactorActionsColumn($user, 'two_factor_confirmed_at'))->toBeNull();

        return;
    }

    $this->fail('The wrong code was accepted.');
});

it('turns two-factor authentication off and clears everything', function () {
    $user = twoFactorActionsUser(secret: true, confirmed: true);

    app(DisableTwoFactorAction::class)($user, $user);

    expect(twoFactorActionsColumn($user, 'two_factor_secret'))->toBeNull()
        ->and(twoFactorActionsColumn($user, 'two_factor_recovery_codes'))->toBeNull()
        ->and(twoFactorActionsColumn($user, 'two_factor_confirmed_at'))->toBeNull();
});

it('replaces the recovery codes', function () {
    $user = twoFactorActionsUser(secret: true, confirmed: true);
    $before = twoFactorActionsColumn($user, 'two_factor_recovery_codes');

    app(RegenerateRecoveryCodesAction::class)($user, $user);

    expect(twoFactorActionsColumn($user, 'two_factor_recovery_codes'))->not->toBe($before)
        ->and(app(ShowTwoFactorAction::class)($user, $user)->recoveryCodes)->toHaveCount(8);
});

it('refuses another user as the subject, in every Action', function (string $action) {
    $actor = twoFactorActionsUser();
    $other = twoFactorActionsUser(secret: true);
    $arguments = $action === ConfirmTwoFactorAction::class ? [$actor, $other, '123456'] : [$actor, $other];

    expect(fn () => app($action)(...$arguments))->toThrow(AuthorizationException::class)
        ->and(twoFactorActionsColumn($other, 'two_factor_confirmed_at'))->toBeNull();
})->with([ShowTwoFactorAction::class, EnableTwoFactorAction::class, ConfirmTwoFactorAction::class, DisableTwoFactorAction::class, RegenerateRecoveryCodesAction::class]);
