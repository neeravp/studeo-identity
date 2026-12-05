<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * The route names a restricted account may still use, one list per reason (each list has the page of the password confirmation, because the screens that a
 * restricted account is sent to are behind it). A new route is not
 * on any list: allowing it for a restricted account is a decision, not a default.
 */
final class RestrictedRoutes
{
    /**
     * @var list<string>
     */
    private const array FOR_PASSWORD_CHANGE = [
        'user-password.update',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'logout',
        'identity.email-change.cancel',
    ];

    /**
     * @var list<string>
     */
    private const array FOR_SECOND_FACTOR = [
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'passkey.registration-options',
        'passkey.store',
        'passkey.confirm',
        'passkey.confirm-options',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'logout',
        'identity.passkeys.index',
        'identity.profile.show',
    ];

    /**
     * @var list<string>
     */
    private const array FOR_EMAIL_VERIFICATION = [
        'verification.send',
        'verification.verify',
        'logout',
        'identity.profile.show',
        'user-profile-information.update',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'identity.email-change.confirm',
        'identity.email-change.cancel',
        'identity.email-change.destroy',
    ];

    public function __construct(
        private Repository $config,
    ) {}

    public function allows(RestrictionReason $reason, ?string $routeName): bool
    {
        return $routeName !== null
            && in_array($routeName, [...$this->namesFor($reason), $this->redirectFor($reason)], true);
    }

    /**
     * The route a page request is sent to, or null for the status page. A host that published an
     * older configuration has no such key, which reads as null.
     */
    public function redirectFor(RestrictionReason $reason): ?string
    {
        $name = $this->config->get($reason->redirectKey());

        if ($name !== null && ! is_string($name)) {
            throw new RuntimeException("Configuration key [{$reason->redirectKey()}] must be a route name or null.");
        }

        return $name;
    }

    /**
     * @return list<string>
     */
    private function namesFor(RestrictionReason $reason): array
    {
        return match ($reason) {
            RestrictionReason::PasswordChangeRequired => self::FOR_PASSWORD_CHANGE,
            RestrictionReason::SecondFactorRequired => self::FOR_SECOND_FACTOR,
            RestrictionReason::EmailVerificationRequired => self::FOR_EMAIL_VERIFICATION,
        };
    }
}
