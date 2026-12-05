<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Data\RegisterUserInput;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Exceptions\OwnerDefaultRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Rules\NewAccountRules;
use Studeo\Identity\Support\AccountCreator;
use Studeo\Identity\Support\DefaultRole;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\PasswordBreachCheck;
use Studeo\Identity\Support\PublicAction;

#[PublicAction('Registers a new user account and creates their profile before authentication.')]
final class RegisterUserAction
{
    public function __construct(
        private NewAccountRules $accountRules,
        private AccountCreator $accountCreator,
        private PasswordBreachCheck $breachCheck,
        private DefaultRole $defaultRole,
        private OwnerRole $ownerRole,
    ) {}

    public function __invoke(RegisterUserInput $input): Model
    {
        $defaultSlug = $this->defaultRole->slug();

        if ($this->isProtectedDefaultRole($defaultSlug)) {
            throw new OwnerDefaultRoleException((string) $defaultSlug);
        }

        $normalized = $this->normalizeInput($input);

        $unchecked = $this->breachCheck->watch(fn () => $this->validateInput($normalized));

        $user = $this->persistRegistration($normalized, $defaultSlug, $unchecked);

        $this->dispatchRoleAssignedEvent($user, $defaultSlug);

        return $user;
    }

    private function isProtectedDefaultRole(?string $defaultSlug): bool
    {
        return $defaultSlug !== null && $this->ownerRole->is($defaultSlug);
    }

    /**
     * @param  array{name: string, email: string, password: string, password_confirmation: string}  $data
     */
    private function persistRegistration(array $data, ?string $defaultSlug, bool $unchecked): Model
    {
        return $this->accountCreator->create(
            $data['name'],
            $data['email'],
            Hash::make($data['password']),
            function (Model $user) use ($defaultSlug, $unchecked): void {
                $this->attachDefaultRole($user, $defaultSlug);
                UserProfile::trackPassword($user, $unchecked);
            },
        );
    }

    private function attachDefaultRole(Model $user, ?string $defaultSlug): void
    {
        if ($defaultSlug === null) {
            return;
        }

        $role = Role::query()->forSlug($defaultSlug)->first();

        if ($role === null) {
            throw new RoleNotFoundException($defaultSlug);
        }

        $role->users()->attach($user->getKey());
    }

    private function dispatchRoleAssignedEvent(Model $user, ?string $defaultSlug): void
    {
        if ($defaultSlug === null) {
            return;
        }

        event(new UserRoleAssigned($user, $defaultSlug));
    }

    /**
     * @return array{name: string, email: string, password: string, password_confirmation: string}
     */
    private function normalizeInput(RegisterUserInput $input): array
    {
        return [
            'name' => trim($input->name),
            'email' => EmailRules::normalize($input->email),
            'password' => $input->password,
            'password_confirmation' => $input->passwordConfirmation,
        ];
    }

    /**
     * @param  array{name: string, email: string, password: string, password_confirmation: string}  $data
     */
    private function validateInput(array $data): void
    {
        Validator::make($data, $this->accountRules->withPassword())->validate();
    }
}
