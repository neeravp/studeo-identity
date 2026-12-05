<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Studeo\Identity\Data\CreateUserInput;
use Studeo\Identity\Events\UserInvited;
use Studeo\Identity\Exceptions\InvitationsUnavailableException;
use Studeo\Identity\Exceptions\OwnerRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Notifications\UserInvitationNotification;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Rules\NewAccountRules;
use Studeo\Identity\Support\AccountCreator;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Slug;

final class CreateUserAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private NewAccountRules $accountRules,
        private AccountCreator $accountCreator,
        private RoleHierarchy $tiers,
    ) {}

    public function __invoke(Authenticatable $actor, CreateUserInput $input): Model
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->ensureInvitationsAvailable();
        $normalized = $this->normalizeInput($input);
        $this->validateInput($normalized);
        $roleModels = $this->resolveRoles($actor, $normalized['roles']);

        $user = $this->persistUser($normalized, $roleModels);

        $this->sendInvitationAndDispatchEvent($actor, $user);

        return $user;
    }

    private function ensureInvitationsAvailable(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            throw new InvitationsUnavailableException;
        }
    }

    /**
     * @return array{name: string, email: string, roles: list<string>}
     */
    private function normalizeInput(CreateUserInput $input): array
    {
        return [
            'name' => trim($input->name),
            'email' => EmailRules::normalize($input->email),
            'roles' => array_values(array_map(Slug::normalize(...), $input->roles)),
        ];
    }

    /**
     * @param  array{name: string, email: string, roles: list<string>}  $data
     */
    private function validateInput(array $data): void
    {
        Validator::make($data, [
            ...$this->accountRules->withoutPassword(),
            'roles' => ['array'],
            'roles.*' => ['string', 'min:1'],
        ])->validate();
    }

    /**
     * @param  list<string>  $roles
     * @return list<Role>
     */
    private function resolveRoles(Authenticatable $actor, array $roles): array
    {
        $uniqueRoles = array_values(array_unique($roles));
        $this->ensureNoProtectedRoles($uniqueRoles);
        $models = $this->findRolesBySlugs($uniqueRoles);
        $this->tiers->ensureMayGive($actor, $uniqueRoles);

        return $models;
    }

    /**
     * @param  list<string>  $roles
     */
    private function ensureNoProtectedRoles(array $roles): void
    {
        foreach ($roles as $slug) {
            $this->ensureNotProtectedRole($slug);
        }
    }

    private function ensureNotProtectedRole(string $slug): void
    {
        if ($this->ownerRole->is($slug)) {
            throw new OwnerRoleException($slug);
        }
    }

    /**
     * @param  list<string>  $roles
     * @return list<Role>
     */
    private function findRolesBySlugs(array $roles): array
    {
        $models = [];
        foreach ($roles as $slug) {
            $models[] = $this->findRoleBySlug($slug);
        }

        return $models;
    }

    private function findRoleBySlug(string $slug): Role
    {
        return Role::query()->forSlug($slug)->first()
            ?? throw new RoleNotFoundException($slug);
    }

    /**
     * @param  array{name: string, email: string, roles: list<string>}  $data
     * @param  list<Role>  $roleModels
     */
    private function persistUser(array $data, array $roleModels): Model
    {
        return $this->accountCreator->create(
            $data['name'],
            $data['email'],
            Hash::make(Str::random(64)),
            fn (Model $user) => $this->attachRoles($user, $roleModels),
            now(),
        );
    }

    /**
     * @param  list<Role>  $roleModels
     */
    private function attachRoles(Model $user, array $roleModels): void
    {
        foreach ($roleModels as $role) {
            $role->users()->attach($user->getKey());
        }
    }

    private function sendInvitationAndDispatchEvent(Authenticatable $actor, Model $user): void
    {
        /** @var CanResetPassword $user */
        $token = Password::createToken($user);
        Notification::send($user, new UserInvitationNotification($token));
        event(new UserInvited($user->getKey(), $actor->getAuthIdentifier(), false));
    }
}
