<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Events\UserDeleted;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserDeletedNotification;
use Studeo\Identity\Support\ManagementReason;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\PasswordResetTokens;
use Studeo\Identity\Support\UserSessions;

final class DeleteUserAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private ManagementReason $managementReason,
        private UserSessions $userSessions,
        private PasswordResetTokens $passwordResetTokens,
        private AvatarStorage $avatars,
    ) {}

    public function __invoke(Authenticatable $actor, Model $target, ?string $reason = null): void
    {
        Gate::forUser($actor)->authorize('identity.delete-user', $target);

        $checkedReason = $this->managementReason->check($reason);
        $email = $this->resolveTargetEmail($target);

        $avatar = DB::transaction(fn (): ?string => $this->performDeletion($target));

        DeleteStoredAvatar::releasing($avatar, $this->avatars);

        $this->dispatchDeletedEvent($actor, $target, $email, $checkedReason);
        $this->sendDeletedNotification($email, $checkedReason);
    }

    private function performDeletion(Model $target): ?string
    {
        Role::ensureOwnerRoleNotSolelyHeldBy($target, $this->ownerRole);

        UsernameReservation::reserveForDeletedUser($target);

        $this->userSessions->endSessions($target);

        $this->passwordResetTokens->deleteFor($target);

        $avatar = UserProfile::query()->forUser($target)->value('avatar');

        $target->delete();

        return is_string($avatar) ? $avatar : null;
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

    private function dispatchDeletedEvent(Authenticatable $actor, Model $target, ?string $email, ?string $reason): void
    {
        event(new UserDeleted(
            $target->getKey(),
            $actor->getAuthIdentifier(),
            $email,
            $reason,
        ));
    }

    private function sendDeletedNotification(?string $email, ?string $reason): void
    {
        if ($email === null) {
            return;
        }

        Notification::route('mail', $email)->notify(new UserDeletedNotification($reason));
    }
}
