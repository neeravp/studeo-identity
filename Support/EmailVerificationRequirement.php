<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Whether a user must still verify the email address. Only a user model that implements
 * `MustVerifyEmail` can be asked: a host that does not verify has an empty `email_verified_at`
 * for everybody, and the bare column would lock all of them out.
 */
final class EmailVerificationRequirement
{
    private const string KEY = 'identity.require_verified_email';

    public function __construct(
        private Repository $config,
    ) {}

    public function appliesTo(Model $user): bool
    {
        return $this->isRequired() && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }

    private function isRequired(): bool
    {
        $required = $this->config->get(self::KEY);

        if (! is_bool($required)) {
            throw new RuntimeException('Configuration key ['.self::KEY.'] must be true or false.');
        }

        return $required;
    }
}
