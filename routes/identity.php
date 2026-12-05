<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\ConfirmedPasswordStatusController;
use Laravel\Fortify\Http\Controllers\EmailVerificationNotificationController;
use Laravel\Fortify\Http\Controllers\NewPasswordController;
use Laravel\Fortify\Http\Controllers\PasswordController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\ProfileInformationController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\VerifyEmailController;
use Laravel\Fortify\RoutePath;
use Laravel\Passkeys\Http\Controllers\PasskeyConfirmationController;
use Laravel\Passkeys\Http\Controllers\PasskeyLoginController;
use Laravel\Passkeys\Http\Controllers\PasskeyRegistrationController;
use Studeo\Identity\Http\Controllers\CancelEmailChangeController;
use Studeo\Identity\Http\Controllers\ConfirmedTwoFactorAuthenticationController;
use Studeo\Identity\Http\Controllers\ConfirmEmailChangeController;
use Studeo\Identity\Http\Controllers\PasskeyDeleteController;
use Studeo\Identity\Http\Controllers\RecoveryCodeController;
use Studeo\Identity\Http\Controllers\TwoFactorAuthenticationController;
use Studeo\Identity\Http\Controllers\TwoFactorSetupController;
use Studeo\Identity\Support\CredentialRateLimiters;
use Studeo\Identity\Support\PasswordConfirmation;
use Studeo\Identity\Support\RouteGroups;

$limiters = app(CredentialRateLimiters::class);
$loginLimiter = $limiters->name('login');
$registerLimiter = $limiters->name('register');
$passwordConfirmLimiter = $limiters->name('password_confirm');
$passwordResetLimiter = $limiters->name('password_reset');
$passwordChangeLimiter = $limiters->name('password_change');
$accountUpdateLimiter = $limiters->name('account_update');
$verificationLimiter = $limiters->name('verification');
$twoFactorLimiter = $limiters->name('two_factor');
$sensitiveLimiter = $limiters->name('sensitive');
$passkeysLimiter = $limiters->name('passkeys');

$confirmMiddleware = app(PasswordConfirmation::class)->middleware();
$routeGroups = app(RouteGroups::class);

Route::group(['middleware' => config('fortify.middleware', ['web'])], function () use (
    $loginLimiter,
    $registerLimiter,
    $passwordConfirmLimiter,
    $passwordResetLimiter,
    $passwordChangeLimiter,
    $accountUpdateLimiter,
    $verificationLimiter,
    $twoFactorLimiter,
    $sensitiveLimiter,
    $passkeysLimiter,
    $confirmMiddleware,
    $routeGroups,
): void {
    $guard = (string) config('fortify.guard');
    $authMiddleware = config('fortify.auth_middleware', 'auth').':'.$guard;
    $guestMiddleware = 'guest:'.$guard;

    if ($routeGroups->enabled('credentials')) {
        Route::post(RoutePath::for('login', '/login'), [AuthenticatedSessionController::class, 'store'])
            ->middleware([
                $guestMiddleware,
                "throttle:{$loginLimiter}",
            ])
            ->name('login.store');

        Route::post(RoutePath::for('logout', '/logout'), [AuthenticatedSessionController::class, 'destroy'])
            ->middleware([$authMiddleware])
            ->name('logout');

        Route::get(RoutePath::for('password.confirmation', '/user/confirmed-password-status'), [ConfirmedPasswordStatusController::class, 'show'])
            ->middleware([$authMiddleware])
            ->name('password.confirmation');

        Route::post(RoutePath::for('password.confirm', '/user/confirm-password'), [ConfirmablePasswordController::class, 'store'])
            ->middleware([
                $authMiddleware,
                "throttle:{$passwordConfirmLimiter}",
            ])
            ->name('password.confirm.store');

        if (Features::enabled(Features::resetPasswords())) {
            Route::post(RoutePath::for('password.email', '/forgot-password'), [PasswordResetLinkController::class, 'store'])
                ->middleware([
                    $guestMiddleware,
                    "throttle:{$passwordResetLimiter}",
                    'identity.refuse-suspended-reset:link',
                ])
                ->name('password.email');

            Route::post(RoutePath::for('password.update', '/reset-password'), [NewPasswordController::class, 'store'])
                ->middleware([
                    $guestMiddleware,
                    "throttle:{$passwordResetLimiter}",
                    'identity.refuse-suspended-reset:complete',
                ])
                ->name('password.update');
        }

        if (Features::enabled(Features::registration())) {
            Route::post(RoutePath::for('register', '/register'), [RegisteredUserController::class, 'store'])
                ->middleware([
                    $guestMiddleware,
                    "throttle:{$registerLimiter}",
                ])
                ->name('register.store');
        }

        if (Features::enabled(Features::emailVerification())) {
            Route::get(RoutePath::for('verification.verify', '/email/verify/{id}/{hash}'), [VerifyEmailController::class, '__invoke'])
                ->middleware([
                    $authMiddleware,
                    'signed',
                    "throttle:{$verificationLimiter}",
                ])
                ->name('verification.verify');

            Route::post(RoutePath::for('verification.send', '/email/verification-notification'), [EmailVerificationNotificationController::class, 'store'])
                ->middleware([
                    $authMiddleware,
                    "throttle:{$verificationLimiter}",
                ])
                ->name('verification.send');
        }

        if (Features::enabled(Features::updateProfileInformation())) {
            Route::put(RoutePath::for('user-profile-information.update', '/user/profile-information'), [ProfileInformationController::class, 'update'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$accountUpdateLimiter}",
                ])
                ->name('user-profile-information.update');
        }

        if (Features::enabled(Features::updatePasswords())) {
            Route::put(RoutePath::for('user-password.update', '/user/password'), [PasswordController::class, 'update'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$passwordChangeLimiter}",
                ])
                ->name('user-password.update');
        }

        if (Features::enabled(Features::twoFactorAuthentication())) {
            Route::post(RoutePath::for('two-factor.login', '/two-factor-challenge'), [TwoFactorAuthenticatedSessionController::class, 'store'])
                ->middleware([
                    $guestMiddleware,
                    "throttle:{$twoFactorLimiter}",
                    'identity.pending-login',
                ])
                ->name('two-factor.login.store');

            Route::post(RoutePath::for('two-factor.confirm', '/user/confirmed-two-factor-authentication'), [ConfirmedTwoFactorAuthenticationController::class, 'store'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$twoFactorLimiter}",
                ])
                ->name('two-factor.confirm');

            Route::post(RoutePath::for('two-factor.enable', '/user/two-factor-authentication'), [TwoFactorAuthenticationController::class, 'store'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('two-factor.enable');

            Route::delete(RoutePath::for('two-factor.disable', '/user/two-factor-authentication'), [TwoFactorAuthenticationController::class, 'destroy'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('two-factor.disable');

            Route::get(RoutePath::for('two-factor.qr-code', '/user/two-factor-qr-code'), [TwoFactorSetupController::class, 'qrCode'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('two-factor.qr-code');

            Route::get(RoutePath::for('two-factor.secret-key', '/user/two-factor-secret-key'), [TwoFactorSetupController::class, 'secretKey'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('two-factor.secret-key');

            Route::get(RoutePath::for('two-factor.recovery-codes', '/user/two-factor-recovery-codes'), [RecoveryCodeController::class, 'index'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('two-factor.recovery-codes');

            Route::post(RoutePath::for('two-factor.recovery-codes', '/user/two-factor-recovery-codes'), [RecoveryCodeController::class, 'store'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('two-factor.regenerate-recovery-codes');
        }

        if (Features::enabled(Features::passkeys())) {
            Route::get(RoutePath::for('passkey.login-options', '/passkeys/login/options'), [PasskeyLoginController::class, 'index'])
                ->middleware([
                    $guestMiddleware,
                    "throttle:{$passkeysLimiter}",
                ])
                ->name('passkey.login-options');

            Route::post(RoutePath::for('passkey.login', '/passkeys/login'), [PasskeyLoginController::class, 'store'])
                ->middleware([
                    $guestMiddleware,
                    "throttle:{$passkeysLimiter}",
                ])
                ->name('passkey.login');

            Route::get(RoutePath::for('passkey.confirm-options', '/passkeys/confirm/options'), [PasskeyConfirmationController::class, 'index'])
                ->middleware([
                    $authMiddleware,
                    "throttle:{$passkeysLimiter}",
                ])
                ->name('passkey.confirm-options');

            Route::post(RoutePath::for('passkey.confirm', '/passkeys/confirm'), [PasskeyConfirmationController::class, 'store'])
                ->middleware([
                    $authMiddleware,
                    "throttle:{$passkeysLimiter}",
                ])
                ->name('passkey.confirm');

            Route::get(RoutePath::for('passkey.registration-options', '/user/passkeys/options'), [PasskeyRegistrationController::class, 'index'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$passkeysLimiter}",
                ])
                ->name('passkey.registration-options');

            Route::post(RoutePath::for('passkey.store', '/user/passkeys'), [PasskeyRegistrationController::class, 'store'])
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$passkeysLimiter}",
                ])
                ->name('passkey.store');

            Route::delete(RoutePath::for('passkey.destroy', '/user/passkeys/{passkey}'), PasskeyDeleteController::class)
                ->middleware([
                    $authMiddleware,
                    $confirmMiddleware,
                    "throttle:{$sensitiveLimiter}",
                ])
                ->name('passkey.destroy');
        }
    }

    if ($routeGroups->enabled('account')) {
        Route::get('/identity/email-change/{change}/confirm', ConfirmEmailChangeController::class)
            ->where('change', '[0-9]{1,18}')
            ->middleware([
                $authMiddleware,
                'signed',
                "throttle:{$verificationLimiter}",
            ])
            ->name('identity.email-change.confirm');

        Route::get('/identity/email-change/{change}/cancel', CancelEmailChangeController::class)
            ->where('change', '[0-9]{1,18}')
            ->middleware([
                'signed',
                "throttle:{$verificationLimiter}",
            ])
            ->name('identity.email-change.cancel');
    }
});
