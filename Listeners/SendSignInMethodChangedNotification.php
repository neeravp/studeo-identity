<?php

declare(strict_types=1);

namespace Studeo\Identity\Listeners;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\SignInMethodChangedNotification;
use Studeo\Identity\Support\SignInMethodChange;

/**
 * Tells the owner of an account by mail when a way of signing in changed.
 */
final class SendSignInMethodChangedNotification
{
    public function passkeyRegistered(PasskeyRegistered $event): void
    {
        $this->notify($event->user, SignInMethodChange::PasskeyRegistered, $event->passkey->name);
    }

    public function passkeyDeleted(PasskeyDeleted $event): void
    {
        $this->notify($event->user, SignInMethodChange::PasskeyDeleted, $event->passkey->name);
    }

    public function secondFactorEnabled(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->notify($event->user, SignInMethodChange::SecondFactorEnabled);
    }

    public function secondFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        if (! $this->wasActive($event->user)) {
            return;
        }

        $this->notify($event->user, SignInMethodChange::SecondFactorDisabled);
    }

    public function recoveryCodesRegenerated(RecoveryCodesGenerated $event): void
    {
        $this->notify($event->user, SignInMethodChange::RecoveryCodesRegenerated);
    }

    public function passwordReset(PasswordReset $event): void
    {
        if ($this->setTheFirstPassword($event->user)) {
            return;
        }

        $this->notify($event->user, SignInMethodChange::PasswordChanged);
    }

    public function passwordUpdated(PasswordUpdatedViaController $event): void
    {
        $this->notify($event->user, SignInMethodChange::PasswordChanged);
    }

    private function wasActive(Authenticatable $user): bool
    {
        return $user instanceof Model && ($user->getPrevious()['two_factor_confirmed_at'] ?? null) !== null;
    }

    /**
     * An accepted invitation sets the first password. Whether the invitation listener ran before or
     * after this one, the profile then shows an invitation not accepted, or accepted within the
     * minute before the password was saved.
     */
    private function setTheFirstPassword(Authenticatable $user): bool
    {
        if (! $user instanceof Model) {
            return false;
        }

        $profile = UserProfile::query()->forUser($user)->first();

        if (! $this->wasInvited($profile)) {
            return false;
        }

        return $this->acceptedJustNowOrNotYet($profile, $user->getAttribute('updated_at'));
    }

    /**
     * @phpstan-assert-if-true UserProfile $profile
     */
    private function wasInvited(?UserProfile $profile): bool
    {
        return $profile !== null && $profile->invited_at !== null;
    }

    private function acceptedJustNowOrNotYet(UserProfile $profile, mixed $savedAt): bool
    {
        if ($profile->invitation_accepted_at === null) {
            return true;
        }

        if (! $savedAt instanceof DateTimeInterface) {
            return false;
        }

        return $profile->invitation_accepted_at->greaterThan(CarbonImmutable::instance($savedAt)->subMinute());
    }

    private function notify(Authenticatable $user, SignInMethodChange $change, ?string $passkeyName = null): void
    {
        $email = $user instanceof Model ? $user->getAttribute('email') : null;

        if (! $this->hasValidEmail($email)) {
            return;
        }

        Notification::route('mail', $email)->notify(
            new SignInMethodChangedNotification($change, CarbonImmutable::now(), $passkeyName)
        );
    }

    private function hasValidEmail(mixed $email): bool
    {
        return is_string($email) && $email !== '';
    }
}
