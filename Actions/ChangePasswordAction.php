<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Data\ChangePasswordInput;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\PasswordRules;
use Studeo\Identity\Support\PasswordBreachCheck;

final class ChangePasswordAction
{
    public function __construct(
        private PasswordRules $passwordRules,
        private PasswordBreachCheck $breachCheck,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, ChangePasswordInput $input): void
    {
        Gate::forUser($actor)->authorize('identity.update-password', $user);

        $this->ensureCurrentPasswordMatches($user, $input->currentPassword);
        $unchecked = $this->breachCheck->watch(fn () => $this->validateNewPassword($input));
        $discarded = DB::transaction(function () use ($user, $input): ?string {
            $this->updatePassword($user, $input->password);

            return PendingEmailChange::discardOpenFor($user);
        });
        UserProfile::trackPassword($user, $unchecked);

        if ($discarded !== null) {
            event(new EmailChangeCancelled($user->getKey(), $discarded));
        }
    }

    private function ensureCurrentPasswordMatches(Model $user, string $currentPassword): void
    {
        $hash = $user instanceof Authenticatable ? $user->getAuthPassword() : (string) $user->getAttribute('password');

        if (! Hash::check($currentPassword, $hash)) {
            throw ValidationException::withMessages([
                'current_password' => [trans('validation.current_password')],
            ]);
        }
    }

    private function validateNewPassword(ChangePasswordInput $input): void
    {
        Validator::make([
            'password' => $input->password,
            'password_confirmation' => $input->passwordConfirmation,
        ], [
            'password' => [
                'required',
                'confirmed',
                $this->passwordRules->make(),
            ],
        ])->validate();
    }

    private function updatePassword(Model $user, string $password): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
        ])->save();
    }
}
