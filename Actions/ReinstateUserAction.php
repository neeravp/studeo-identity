<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Events\UserReinstated;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\UserReinstatedNotification;
use Studeo\Identity\Support\ManagementReason;

final class ReinstateUserAction
{
    public function __construct(
        private ManagementReason $managementReason,
    ) {}

    public function __invoke(Authenticatable $actor, Model $target, ?string $reason = null): void
    {
        Gate::forUser($actor)->authorize('identity.suspend-user', $target);

        $checkedReason = $this->managementReason->check($reason);

        DB::transaction(fn () => $this->performReinstatement($target));

        $this->dispatchReinstatedEvent($actor, $target, $checkedReason);
        $this->sendReinstatementNotification($target, $checkedReason);
    }

    private function performReinstatement(Model $target): void
    {
        $profile = $this->requireSuspendedProfile($this->findProfileWithLock($target));

        $profile->forceFill(['suspended_at' => null])->save();
    }

    private function findProfileWithLock(Model $target): ?UserProfile
    {
        return UserProfile::query()
            ->where('user_id', $target->getKey())
            ->lockForUpdate()
            ->first();
    }

    private function requireSuspendedProfile(?UserProfile $profile): UserProfile
    {
        if ($this->isNotSuspended($profile)) {
            throw ValidationException::withMessages([
                'user' => ['The user is not suspended.'],
            ]);
        }

        assert($profile !== null);

        return $profile;
    }

    private function isNotSuspended(?UserProfile $profile): bool
    {
        return $profile === null || ! $profile->isSuspended();
    }

    private function dispatchReinstatedEvent(Authenticatable $actor, Model $target, ?string $reason): void
    {
        event(new UserReinstated($target->getKey(), $actor->getAuthIdentifier(), $reason));
    }

    private function sendReinstatementNotification(Model $target, ?string $reason): void
    {
        Notification::send($target, new UserReinstatedNotification($reason));
    }
}
