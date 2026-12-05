<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Events\UserEmailChangedByAdministrator;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Notifications\EmailChangedByAdministratorNotification;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Support\PasswordResetTokens;
use Studeo\Identity\Support\UserSessions;

final class ChangeUserEmailAction
{
    public function __construct(
        private UserSessions $userSessions,
        private PasswordResetTokens $passwordResetTokens,
    ) {}

    public function __invoke(Authenticatable $actor, Model $target, string $email): void
    {
        Gate::forUser($actor)->authorize('identity.change-user-email', $target);

        $newEmail = EmailRules::normalize($email);
        $oldEmail = DB::transaction(fn (): string => $this->performChange($target, $newEmail));

        $this->announce($actor, $target->refresh(), $oldEmail, $newEmail);
    }

    private function performChange(Model $target, string $newEmail): string
    {
        $user = $target->newQuery()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
        $oldEmail = (string) $user->getAttribute('email');

        $this->validate($user, $newEmail, $oldEmail);
        $this->revokeAccess($user);
        $this->moveAddress($user, $oldEmail, $newEmail);

        return $oldEmail;
    }

    private function moveAddress(Model $user, string $oldEmail, string $newEmail): void
    {
        $user->forceFill(['email' => $newEmail, 'email_verified_at' => null])->save();
        $this->recordChange($user, $oldEmail, $newEmail);
    }

    private function revokeAccess(Model $user): void
    {
        $this->userSessions->endSessions($user);
        $this->userSessions->clearRememberToken($user);
        $this->passwordResetTokens->deleteFor($user);
    }

    private function validate(Model $user, string $newEmail, string $oldEmail): void
    {
        Validator::make(['email' => $newEmail], ['email' => EmailRules::forUser($user)])->validate();

        if ($newEmail === $oldEmail) {
            throw ValidationException::withMessages([
                'email' => ['The email address is unchanged.'],
            ]);
        }
    }

    private function recordChange(Model $user, string $oldEmail, string $newEmail): void
    {
        PendingEmailChange::query()->pending()->forUser($user)->delete();

        $now = now();

        PendingEmailChange::create([
            'user_id' => $user->getKey(),
            'new_email' => $newEmail,
            'old_email' => $oldEmail,
            'requested_at' => $now,
            'confirmed_at' => $now,
            'apply_after' => $now,
            'applied_at' => $now,
        ]);
    }

    private function announce(Authenticatable $actor, Model $target, string $oldEmail, string $newEmail): void
    {
        if ($target instanceof MustVerifyEmail) {
            $target->sendEmailVerificationNotification();
        }

        Notification::route('mail', $oldEmail)->notify(new EmailChangedByAdministratorNotification($oldEmail, $newEmail));
        Notification::route('mail', $newEmail)->notify(new EmailChangedByAdministratorNotification($oldEmail, $newEmail));

        event(new UserEmailChangedByAdministrator($target->getKey(), $actor->getAuthIdentifier(), $oldEmail, $newEmail));
    }
}
