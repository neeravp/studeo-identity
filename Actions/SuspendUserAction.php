<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Studeo\Identity\Events\UserSuspended;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserSuspendedNotification;
use Studeo\Identity\Support\ManagementReason;
use Studeo\Identity\Support\PasswordResetTokens;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Support\UserSessions;

final class SuspendUserAction
{
    public function __construct(
        private ManagementReason $managementReason,
        private UserProfileAllocator $userProfileAllocator,
        private UserSessions $userSessions,
        private PasswordResetTokens $passwordResetTokens,
    ) {}

    public function __invoke(Authenticatable $actor, Model $target, ?string $reason = null): void
    {
        Gate::forUser($actor)->authorize('identity.suspend-user', $target);

        $checkedReason = $this->managementReason->check($reason);

        DB::transaction(fn () => $this->performSuspension($target));

        $this->dispatchSuspendedEvent($actor, $target, $checkedReason);
        $this->sendSuspensionNotification($target, $checkedReason);
    }

    private function performSuspension(Model $target): void
    {
        $profile = $this->lockOrCreateProfile($target);

        $this->ensureNotAlreadySuspended($profile);

        $profile->forceFill(['suspended_at' => now()])->save();

        $this->userSessions->endSessions($target);
        $this->userSessions->clearRememberToken($target);
        $this->passwordResetTokens->deleteFor($target);
        PendingEmailChange::query()->pending()->forUser($target)->delete();
    }

    private function lockOrCreateProfile(Model $target): UserProfile
    {
        $profile = $this->findProfileWithLock($target);

        if ($profile === null) {
            $this->userProfileAllocator->allocate($target);
            $profile = $this->findProfileWithLock($target);
        }

        return $profile ?? throw new RuntimeException('Failed to allocate user profile.');
    }

    private function findProfileWithLock(Model $target): ?UserProfile
    {
        return UserProfile::query()
            ->where('user_id', $target->getKey())
            ->lockForUpdate()
            ->first();
    }

    private function ensureNotAlreadySuspended(UserProfile $profile): void
    {
        if ($profile->isSuspended()) {
            throw ValidationException::withMessages([
                'user' => ['The user is already suspended.'],
            ]);
        }
    }

    private function dispatchSuspendedEvent(Authenticatable $actor, Model $target, ?string $reason): void
    {
        event(new UserSuspended($target->getKey(), $actor->getAuthIdentifier(), $reason));
    }

    private function sendSuspensionNotification(Model $target, ?string $reason): void
    {
        Notification::send($target, new UserSuspendedNotification($reason));
    }
}
