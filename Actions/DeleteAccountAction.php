<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Events\DeletingAccount;
use Studeo\Identity\Events\UserDeleted;
use Studeo\Identity\Exceptions\AccountDeletionVetoedException;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserDeletedNotification;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\PasswordResetTokens;
use Studeo\Identity\Support\UserSessions;

/**
 * Deletes the signed-in user's account.
 *
 * The deletion core is shared with DeleteUserAction: the guard for the last holder of the owner role is Role::ensureOwnerRoleNotSolelyHeldBy and the reservation of the username is UsernameReservation::reserveForDeletedUser.
 */
final class DeleteAccountAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private UserSessions $userSessions,
        private PasswordResetTokens $passwordResetTokens,
        private AvatarStorage $avatars,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $email = $this->resolveTargetEmail($user);

        $avatar = DB::transaction(fn (): ?string => $this->performDeletion($user));

        DeleteStoredAvatar::releasing($avatar, $this->avatars);

        event(new UserDeleted(
            $user->getKey(),
            $actor->getAuthIdentifier(),
            $email,
            null,
        ));

        $this->sendDeletedNotification($email);
    }

    private function performDeletion(Model $target): ?string
    {
        Role::ensureOwnerRoleNotSolelyHeldBy($target, $this->ownerRole);

        $this->allowListenersToVeto($target);

        UsernameReservation::reserveForDeletedUser($target);

        $this->userSessions->endSessions($target);

        $this->passwordResetTokens->deleteFor($target);

        $avatar = UserProfile::query()->forUser($target)->value('avatar');

        $target->delete();

        return is_string($avatar) ? $avatar : null;
    }

    private function allowListenersToVeto(Model $target): void
    {
        $deleting = new DeletingAccount($target);

        event($deleting);

        if ($deleting->isVetoed()) {
            throw new AccountDeletionVetoedException((string) $deleting->vetoReason());
        }
    }

    private function resolveTargetEmail(Model $target): ?string
    {
        $email = $target->getAttribute('email');

        if (! $this->isNonEmptyString($email)) {
            return null;
        }

        return $email;
    }

    private function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    private function sendDeletedNotification(?string $email): void
    {
        if ($email === null) {
            return;
        }

        Notification::route('mail', $email)->notify(new UserDeletedNotification(null, true));
    }
}
