<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\PasswordResetTokens;
use Studeo\Identity\Support\PublicAction;
use Studeo\Identity\Support\UserKey;
use Studeo\Identity\Support\UserSessions;

#[PublicAction('Cancels a pending email change from the signed link mailed to the old address, where nobody is signed in.')]
final class CancelEmailChangeAction
{
    public function __construct(
        private readonly UserSessions $userSessions,
        private readonly PasswordResetTokens $passwordResetTokens,
    ) {}

    public function __invoke(int|string $changeId): void
    {
        [$user, $change] = DB::transaction(fn () => $this->remove($changeId));

        event(new EmailChangeCancelled($user->getKey(), $change->new_email));

        if ($this->isPasswordResetAllowed($user)) {
            $this->passwordResetTokens->sendLinkTo($change->old_email);
        }
    }

    private function isPasswordResetAllowed(Model $user): bool
    {
        return Features::enabled(Features::resetPasswords()) && ! UserProfile::query()->forUser($user)->suspended()->exists();
    }

    /**
     * @return array{0: Model, 1: PendingEmailChange}
     */
    private function remove(int|string $changeId): array
    {
        $change = PendingEmailChange::query()
            ->pending()
            ->whereKey($changeId)
            ->lockForUpdate()
            ->first() ?? throw new EmailChangeNotPendingException;

        $user = UserKey::model()->newQuery()->find($change->user_id) ?? throw new EmailChangeNotPendingException;

        $change->delete();

        $this->userSessions->endSessions($user);
        $this->userSessions->clearRememberToken($user);
        $this->passwordResetTokens->deleteFor($user);

        return [$user, $change];
    }
}
