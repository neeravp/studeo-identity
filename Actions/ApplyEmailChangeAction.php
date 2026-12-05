<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Events\EmailChangeApplied;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\EmailChangeAppliedNotification;
use Studeo\Identity\Support\PublicAction;
use Studeo\Identity\Support\UserKey;

#[PublicAction('Applies a confirmed email change whose time has come, from the confirm Action, the sign-in and the console command, where nobody acts.')]
final class ApplyEmailChangeAction
{
    public function __invoke(int|string $changeId): bool
    {
        [$applied, $taken] = DB::transaction(fn (): array => $this->settle($changeId));

        if ($applied !== null) {
            $this->announce($applied);

            return true;
        }

        if ($taken !== null) {
            event(new EmailChangeCancelled($taken->user_id, $taken->new_email));
        }

        return false;
    }

    /**
     * @return array{0: ?PendingEmailChange, 1: ?PendingEmailChange}
     */
    private function settle(int|string $changeId): array
    {
        $change = $this->findDueChange($changeId);

        if ($change === null) {
            return [null, null];
        }

        return $this->settleDueChange($change);
    }

    /**
     * @return array{0: ?PendingEmailChange, 1: ?PendingEmailChange}
     */
    private function settleDueChange(PendingEmailChange $change): array
    {
        $user = $this->findUnsuspendedOwner($change);

        if ($user === null) {
            return [null, null];
        }

        if ($this->isAddressTaken($change, $user)) {
            $change->delete();

            return [null, $change];
        }

        $this->moveAccount($user, $change);

        return [$change, null];
    }

    private function findDueChange(int|string $changeId): ?PendingEmailChange
    {
        $change = PendingEmailChange::query()->pending()->whereKey($changeId)->lockForUpdate()->first();

        if ($change === null) {
            return null;
        }

        return $this->isDue($change) ? $change : null;
    }

    private function findUnsuspendedOwner(PendingEmailChange $change): ?Model
    {
        $user = UserKey::model()->newQuery()->whereKey($change->user_id)->lockForUpdate()->first();

        if ($user === null) {
            return null;
        }

        return UserProfile::isUserSuspended($user) ? null : $user;
    }

    private function isAddressTaken(PendingEmailChange $change, Model $user): bool
    {
        return UserKey::model()->newQuery()->where('email', $change->new_email)->whereKeyNot($user->getKey())->exists();
    }

    private function moveAccount(Model $user, PendingEmailChange $change): void
    {
        $now = now();

        $user->forceFill(['email' => $change->new_email, 'email_verified_at' => $now])->save();
        $change->forceFill(['applied_at' => $now])->save();
    }

    private function isDue(PendingEmailChange $change): bool
    {
        return $change->confirmed_at !== null && $change->apply_after !== null && ! $change->apply_after->isFuture();
    }

    private function announce(PendingEmailChange $change): void
    {
        Notification::route('mail', $change->old_email)
            ->notify(new EmailChangeAppliedNotification($change->old_email, $change->new_email));
        Notification::route('mail', $change->new_email)
            ->notify(new EmailChangeAppliedNotification($change->old_email, $change->new_email));

        event(new EmailChangeApplied($change->user_id, $change->old_email, $change->new_email));
    }
}
