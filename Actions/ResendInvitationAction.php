<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Studeo\Identity\Events\UserInvited;
use Studeo\Identity\Exceptions\InvitationNotPendingException;
use Studeo\Identity\Exceptions\InvitationsUnavailableException;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserInvitationNotification;

final class ResendInvitationAction
{
    public function __invoke(Authenticatable $actor, Model $user): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->ensureInvitationsAvailable();
        $profile = $this->resolvePendingProfile($user);
        $this->ensureNotSuspended($profile);

        $this->resendInvitation($actor, $user, $profile);
    }

    private function ensureNotSuspended(UserProfile $profile): void
    {
        if ($profile->isSuspended()) {
            throw ValidationException::withMessages([
                'user' => ['A suspended user cannot be sent an invitation.'],
            ]);
        }
    }

    private function ensureInvitationsAvailable(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            throw new InvitationsUnavailableException;
        }
    }

    private function resolvePendingProfile(Model $user): UserProfile
    {
        $profile = UserProfile::query()->where('user_id', $user->getKey())->first();

        if ($this->isNotPending($profile)) {
            throw new InvitationNotPendingException;
        }

        return $profile;
    }

    private function isNotPending(?UserProfile $profile): bool
    {
        return $profile === null
            || $profile->invited_at === null
            || $profile->invitation_accepted_at !== null;
    }

    private function resendInvitation(Authenticatable $actor, Model $user, UserProfile $profile): void
    {
        /** @var CanResetPassword $user */
        $token = Password::createToken($user);
        Notification::send($user, new UserInvitationNotification($token));

        $profile->forceFill(['invited_at' => now()])->save();

        event(new UserInvited($user->getKey(), $actor->getAuthIdentifier(), true));
    }
}
