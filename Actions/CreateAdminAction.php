<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Data\CreateAdminInput;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Exceptions\AdministratorExistsException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Rules\NewAccountRules;
use Studeo\Identity\Support\AccountCreator;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\PasswordBreachCheck;
use Studeo\Identity\Support\PublicAction;

#[PublicAction('Creates the first administrator from the console command or the seeder, where nobody is signed in.')]
final class CreateAdminAction
{
    public function __construct(
        private AdministratorExistsAction $administratorExists,
        private NewAccountRules $accountRules,
        private AccountCreator $accountCreator,
        private PasswordBreachCheck $breachCheck,
        private OwnerRole $ownerRole,
    ) {}

    public function __invoke(CreateAdminInput $input): Model
    {
        $this->ensureNoAdministratorExists();
        $adminRole = $this->resolveAdminRole();
        $normalized = $this->normalizeInput($input);
        $unchecked = $this->breachCheck->watch(fn () => $this->validateInput($normalized));

        $user = $this->persistAdmin($normalized, $adminRole, $unchecked);

        $this->dispatchRoleAssignedEvent($user, $adminRole->slug);

        return $user;
    }

    private function ensureNoAdministratorExists(): void
    {
        if (($this->administratorExists)()) {
            throw new AdministratorExistsException;
        }
    }

    private function resolveAdminRole(): Role
    {
        $slug = $this->ownerRole->slug();

        return Role::query()->forSlug($slug)->first()
            ?? throw new RoleNotFoundException($slug);
    }

    /**
     * @return array{name: string, email: string, password: string, password_confirmation: string}
     */
    private function normalizeInput(CreateAdminInput $input): array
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

    /**
     * @param  array{name: string, email: string, password: string, password_confirmation: string}  $data
     */
    private function persistAdmin(array $data, Role $adminRole, bool $unchecked): Model
    {
        return $this->accountCreator->create(
            $data['name'],
            $data['email'],
            Hash::make($data['password']),
            function (Model $user) use ($adminRole, $unchecked): void {
                $adminRole->users()->attach($user->getKey());
                UserProfile::trackPassword($user, $unchecked);
                $this->markEmailVerified($user);
            },
        );
    }

    /**
     * The operator typed the address at the console or put it in the seeder, and nobody can follow
     * a link before the first sign-in.
     */
    private function markEmailVerified(Model $user): void
    {
        if ($user instanceof MustVerifyEmail) {
            $user->markEmailAsVerified();
        }
    }

    private function dispatchRoleAssignedEvent(Model $user, string $slug): void
    {
        event(new UserRoleAssigned($user, $slug));
    }
}
