<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * A change to the ways a person signs in, as the security notice names it.
 */
enum SignInMethodChange
{
    case PasskeyRegistered;
    case PasskeyDeleted;
    case SecondFactorEnabled;
    case SecondFactorDisabled;
    case RecoveryCodesRegenerated;
    case PasswordChanged;

    public function describe(?string $passkeyName): string
    {
        return match ($this) {
            self::PasskeyRegistered => __('A passkey named :name was added to your account.', ['name' => (string) $passkeyName]),
            self::PasskeyDeleted => __('The passkey named :name was removed from your account.', ['name' => (string) $passkeyName]),
            self::SecondFactorEnabled => __('Two-factor authentication was turned on for your account.'),
            self::SecondFactorDisabled => __('Two-factor authentication was turned off for your account.'),
            self::RecoveryCodesRegenerated => __('The recovery codes of your account were replaced.'),
            self::PasswordChanged => __('The password of your account was changed.'),
        };
    }
}
