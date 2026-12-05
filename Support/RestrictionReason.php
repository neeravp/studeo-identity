<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * Why a signed-in account is restricted. The value is the `code` of the HTTP 428 answer.
 */
enum RestrictionReason: string
{
    case PasswordChangeRequired = 'password_change_required';
    case SecondFactorRequired = 'two_factor_required';
    case EmailVerificationRequired = 'email_verification_required';

    public function message(): string
    {
        return match ($this) {
            self::PasswordChangeRequired => __('You must change your password before you continue.'),
            self::SecondFactorRequired => __('You must set up a second factor before you continue.'),
            self::EmailVerificationRequired => __('You must verify your email address before you continue.'),
        };
    }

    /**
     * The configuration key that names the route a page request is sent to.
     */
    public function redirectKey(): string
    {
        return match ($this) {
            self::PasswordChangeRequired => 'identity.redirect_routes.for_password_change',
            self::SecondFactorRequired => 'identity.redirect_routes.for_second_factor',
            self::EmailVerificationRequired => 'identity.redirect_routes.for_email_verification',
        };
    }
}
