<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;

/**
 * Whether a user has a second factor: a confirmed authenticator secret or a passkey. The one
 * place that answers it, for the profile and for the restriction.
 */
final class SecondFactor
{
    public static function hasConfirmedSecret(Model $user): bool
    {
        return $user->getAttribute('two_factor_secret') !== null
            && $user->getAttribute('two_factor_confirmed_at') !== null;
    }

    /**
     * @return Builder<Passkey>
     */
    public static function passkeysOf(Model $user): Builder
    {
        return Passkeys::passkeyModel()::query()->where('user_id', $user->getKey());
    }

    public static function hasPasskey(Model $user): bool
    {
        return self::passkeysOf($user)->exists();
    }

    /**
     * The confirmed secret is read first: it costs no query.
     */
    public static function isEnrolled(Model $user): bool
    {
        return self::hasConfirmedSecret($user) || self::hasPasskey($user);
    }
}
