<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\DeletePasskey;
use LogicException;
use Studeo\Identity\Data\ResetPasswordInput;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\PasswordRules;
use Studeo\Identity\Support\PasswordBreachCheck;
use Studeo\Identity\Support\PublicAction;
use Studeo\Identity\Support\SecondFactor;

#[PublicAction('Resets user password following token verification before authentication.')]
final class ResetPasswordAction
{
    public function __construct(
        private PasswordRules $passwordRules,
        private PasswordBreachCheck $breachCheck,
        private DeletePasskey $deletePasskey,
    ) {}

    public function __invoke(Model $user, ResetPasswordInput $input): void
    {
        $this->ensureNotSuspended($user);

        $unchecked = $this->breachCheck->watch(fn () => $this->validatePassword($input));

        $discarded = DB::transaction(function () use ($user, $input): ?string {
            $this->updatePassword($user, $input->password);
            $this->removePasskeysWhenAsked($user, $input);

            return PendingEmailChange::discardOpenFor($user);
        });
        UserProfile::trackPassword($user, $unchecked);

        if ($discarded !== null) {
            event(new EmailChangeCancelled($user->getKey(), $discarded));
        }
    }

    private function ensureNotSuspended(Model $user): void
    {
        if (UserProfile::isUserSuspended($user)) {
            throw ValidationException::withMessages([
                Fortify::email() => [__('passwords.token')],
            ]);
        }
    }

    private function validatePassword(ResetPasswordInput $input): void
    {
        Validator::make([
            'password' => $input->password,
            'password_confirmation' => $input->passwordConfirmation,
            'remove_passkeys' => $input->removePasskeys,
        ], [
            'password' => [
                'required',
                'confirmed',
                $this->passwordRules->make(),
            ],
            'remove_passkeys' => ['nullable', 'boolean'],
        ])->validate();
    }

    private function removePasskeysWhenAsked(Model $user, ResetPasswordInput $input): void
    {
        if (! filter_var($input->removePasskeys, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if (! $user instanceof Authenticatable) {
            throw new LogicException('The user model of the password broker must be authenticatable.');
        }

        foreach (SecondFactor::passkeysOf($user)->get() as $passkey) {
            ($this->deletePasskey)($user, $passkey);
        }
    }

    private function updatePassword(Model $user, string $password): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
        ])->save();
    }
}
