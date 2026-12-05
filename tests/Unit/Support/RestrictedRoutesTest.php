<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Studeo\Identity\Support\RestrictedRoutes;
use Studeo\Identity\Support\RestrictionReason;

/**
 * @param  array<string, mixed>  $identity
 */
function restrictedRoutesFor(array $identity = []): RestrictedRoutes
{
    return new RestrictedRoutes(new Repository(['identity' => $identity]));
}

/**
 * @param  list<string|null>  $names
 * @return list<string|null>
 */
function restrictedRoutesAllowed(RestrictedRoutes $routes, RestrictionReason $reason, array $names): array
{
    return array_values(array_filter($names, fn (?string $name): bool => $routes->allows($reason, $name)));
}

it('allows exactly the routes of the password change and the configured redirect route', function () {
    $routes = restrictedRoutesFor(['redirect_routes' => ['for_password_change' => 'host.password']]);
    $names = [
        'user-password.update', 'password.confirm', 'password.confirm.store', 'password.confirmation', 'logout', 'identity.email-change.cancel', 'host.password',
        'identity.profile.show', 'identity.account.destroy', 'verification.send', 'host.other', '', null,
    ];

    expect(restrictedRoutesAllowed($routes, RestrictionReason::PasswordChangeRequired, $names))->toBe([
        'user-password.update', 'password.confirm', 'password.confirm.store', 'password.confirmation', 'logout', 'identity.email-change.cancel', 'host.password',
    ]);
});

it('allows exactly the routes of the email verification and the configured redirect route', function () {
    $routes = restrictedRoutesFor(['redirect_routes' => ['for_email_verification' => 'host.verify']]);
    $names = [
        'verification.send', 'verification.verify', 'logout', 'identity.profile.show', 'user-profile-information.update',
        'password.confirm', 'password.confirm.store', 'password.confirmation', 'identity.email-change.confirm', 'identity.email-change.cancel',
        'identity.email-change.destroy', 'host.verify',
        'user-password.update', 'identity.account.destroy', 'host.password', '', null,
    ];

    expect(restrictedRoutesAllowed($routes, RestrictionReason::EmailVerificationRequired, $names))->toBe([
        'verification.send', 'verification.verify', 'logout', 'identity.profile.show', 'user-profile-information.update',
        'password.confirm', 'password.confirm.store', 'password.confirmation', 'identity.email-change.confirm', 'identity.email-change.cancel',
        'identity.email-change.destroy', 'host.verify',
    ]);
});

it('allows exactly the routes of the second factor and the configured redirect route', function () {
    $routes = restrictedRoutesFor(['redirect_routes' => ['for_second_factor' => 'host.factor']]);
    $allowed = [
        'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes', 'passkey.registration-options', 'passkey.store', 'passkey.confirm',
        'passkey.confirm-options', 'password.confirm', 'password.confirm.store', 'password.confirmation', 'logout', 'identity.passkeys.index',
        'identity.profile.show', 'host.factor',
    ];
    $names = [...$allowed, 'two-factor.disable', 'passkey.destroy', 'user-password.update', 'verification.send', 'host.other', '', null];

    expect(restrictedRoutesAllowed($routes, RestrictionReason::SecondFactorRequired, $names))->toBe($allowed);
});

it('does not allow the redirect route of one reason for the other', function () {
    $routes = restrictedRoutesFor(['redirect_routes' => ['for_password_change' => 'host.password', 'for_email_verification' => 'host.verify']]);

    expect($routes->allows(RestrictionReason::EmailVerificationRequired, 'host.password'))->toBeFalse()
        ->and($routes->allows(RestrictionReason::PasswordChangeRequired, 'host.verify'))->toBeFalse();
});

it('reads a missing redirect key as the status page', function () {
    expect(restrictedRoutesFor()->redirectFor(RestrictionReason::PasswordChangeRequired))->toBeNull()
        ->and(restrictedRoutesFor()->redirectFor(RestrictionReason::EmailVerificationRequired))->toBeNull()
        ->and(restrictedRoutesFor(['redirect_routes' => ['for_password_change' => null]])->redirectFor(RestrictionReason::PasswordChangeRequired))->toBeNull();
});

it('reads the redirect route of each reason from its own key', function () {
    $routes = restrictedRoutesFor(['redirect_routes' => ['for_password_change' => 'host.password', 'for_email_verification' => 'host.verify']]);

    expect($routes->redirectFor(RestrictionReason::PasswordChangeRequired))->toBe('host.password')
        ->and($routes->redirectFor(RestrictionReason::EmailVerificationRequired))->toBe('host.verify');
});

it('refuses a redirect value that is not a route name', function (string $key, RestrictionReason $reason) {
    expect(fn () => restrictedRoutesFor(['redirect_routes' => [$key => 5]])->redirectFor($reason))
        ->toThrow(RuntimeException::class, 'must be a route name or null');
})->with([
    'password change' => ['for_password_change', RestrictionReason::PasswordChangeRequired],
    'email verification' => ['for_email_verification', RestrictionReason::EmailVerificationRequired],
]);

it('refuses a route without a name when no redirect route is configured', function (RestrictionReason $reason) {
    expect(restrictedRoutesFor()->allows($reason, null))->toBeFalse();
})->with([
    'password change' => [RestrictionReason::PasswordChangeRequired],
    'email verification' => [RestrictionReason::EmailVerificationRequired],
]);
