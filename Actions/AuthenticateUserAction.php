<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Studeo\Identity\Exceptions\AccountSuspendedException;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\PasswordRules;
use Studeo\Identity\Support\PasswordBreachCheck;
use Studeo\Identity\Support\PublicAction;
use Studeo\Identity\Support\UserKey;

#[PublicAction('Authenticates a user by email or username mitigating timing attacks.')]
final class AuthenticateUserAction
{
    private ?string $dummyHash = null;

    public function __construct(
        private PasswordRules $passwordRules,
        private UncompromisedVerifier $verifier,
        private PasswordBreachCheck $breachCheck,
    ) {}

    public function __invoke(string $login, string $password): ?Model
    {
        $normalizedLogin = $this->normalizeLogin($login);
        $user = $this->findUserByLogin($normalizedLogin);

        if ($user === null) {
            $this->verifyDummyPassword($password);

            return null;
        }

        return $this->verifyUserPassword($user, $password);
    }

    private function normalizeLogin(string $login): string
    {
        return strtolower(trim($login));
    }

    private function findUserByLogin(string $login): ?Model
    {
        if ($this->isEmailLogin($login)) {
            return $this->findUserByEmail($login);
        }

        return $this->findUserByUsername($login);
    }

    private function isEmailLogin(string $login): bool
    {
        return str_contains($login, '@');
    }

    private function findUserByEmail(string $email): ?Model
    {
        $userModel = UserKey::model();

        return $userModel->newQuery()->where('email', $email)->first();
    }

    private function findUserByUsername(string $username): ?Model
    {
        /** @var UserProfile|null $profile */
        $profile = UserProfile::query()->where('username', $username)->first();

        return $profile?->user;
    }

    private function verifyDummyPassword(string $password): void
    {
        Hash::check($password, $this->resolveDummyHash());
    }

    private function resolveDummyHash(): string
    {
        return $this->dummyHash ??= Hash::make('studeo-identity-timing-safe-dummy-password');
    }

    private function verifyUserPassword(Model $user, string $password): ?Model
    {
        if (! ($user instanceof Authenticatable)) {
            return null;
        }

        if (! Hash::check($password, (string) $user->getAuthPassword())) {
            return null;
        }

        $this->ensureNotSuspended($user);
        $this->recheckUncheckedPassword($user, $password);

        return $user;
    }

    /**
     * A password saved while the breached-password service could not answer is asked about at
     * the next sign-in, the only place the plaintext exists. The sign-in is never refused for it.
     */
    private function recheckUncheckedPassword(Model $user, string $password): void
    {
        if (! $this->awaitsRecheck($user)) {
            return;
        }

        $clean = true;
        $unanswered = $this->breachCheck->watch(function () use (&$clean, $password): void {
            $clean = (bool) $this->verifier->verify([
                'value' => $password,
                'threshold' => $this->passwordRules->uncompromisedThreshold(),
            ]);
        });

        if ($unanswered) {
            $this->breachCheck->rememberUnansweredRecheck($user);

            return;
        }

        UserProfile::settlePasswordCheck($user, breached: ! $clean);
    }

    private function awaitsRecheck(Model $user): bool
    {
        return $this->passwordRules->requiresUncompromised() && $this->isUncheckedAndNotAskedYet($user);
    }

    private function isUncheckedAndNotAskedYet(Model $user): bool
    {
        return ! $this->breachCheck->isRecheckUnanswered($user) && UserProfile::isPasswordUnchecked($user);
    }

    private function ensureNotSuspended(Model $user): void
    {
        if (UserProfile::isUserSuspended($user)) {
            throw AccountSuspendedException::onLogin();
        }
    }
}
