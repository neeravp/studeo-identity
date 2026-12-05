<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Fortify;
use LogicException;
use Studeo\Identity\Data\TwoFactorData;

/**
 * What the user may see of their own two-factor authentication: whether it is on and confirmed, the QR code and the secret key while the secret is not
 * confirmed (the set-up; they are not given again after the confirmation), and the recovery codes as long as there is a secret.
 */
final class ShowTwoFactorAction
{
    public function __invoke(Authenticatable $actor, Model $user): TwoFactorData
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $secret = $this->stored($user, 'two_factor_secret');

        if ($secret === null) {
            return new TwoFactorData(false, false, null, null, null, []);
        }

        $confirmed = $user->getAttribute('two_factor_confirmed_at') !== null;

        return new TwoFactorData(
            enabled: true,
            confirmed: $confirmed,
            qrCodeSvg: $confirmed ? null : $this->fromModel($user, 'twoFactorQrCodeSvg'),
            qrCodeUrl: $confirmed ? null : $this->fromModel($user, 'twoFactorQrCodeUrl'),
            secretKey: $confirmed ? null : $this->decrypted($secret),
            recoveryCodes: $this->recoveryCodes($user),
        );
    }

    private function stored(Model $user, string $column): ?string
    {
        $value = $user->getAttribute($column);

        return $this->isFilledString($value) ? $value : null;
    }

    /**
     * @phpstan-assert-if-true non-empty-string $value
     */
    private function isFilledString(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    private function fromModel(Model $user, string $method): string
    {
        $callable = [$user, $method];

        if (! is_callable($callable)) {
            throw new LogicException('The user model must use the trait Laravel\Fortify\TwoFactorAuthenticatable.');
        }

        $value = $callable();

        return is_string($value) ? $value : throw new LogicException("The method [{$method}] of the user model must give a string.");
    }

    private function decrypted(string $value): string
    {
        $plain = Fortify::currentEncrypter()->decrypt($value);

        return is_string($plain) ? $plain : throw new LogicException('The two-factor secret must decrypt to a string.');
    }

    /**
     * @return list<string>
     */
    private function recoveryCodes(Model $user): array
    {
        $stored = $this->stored($user, 'two_factor_recovery_codes');

        if ($stored === null) {
            return [];
        }

        $codes = json_decode($this->decrypted($stored), true);

        return is_array($codes) ? array_values(array_map(strval(...), $codes)) : [];
    }
}
