<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Studeo\Identity\Events\AdministratorHandedOver;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\AdministratorRoleHandedOverNotification;
use Studeo\Identity\Notifications\AdministratorRoleReceivedNotification;
use Studeo\Identity\Support\OwnerRole;

final class HandOverAdministratorAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private RoleHierarchy $tiers,
    ) {}

    public function __invoke(Authenticatable $actor, Model $target): void
    {
        $actorModel = $this->ensureActorIsModel($actor);
        $adminRole = $this->ownerRole->slug();

        DB::transaction(fn () => $this->performHandover($actor, $actorModel, $target, $adminRole));

        $this->dispatchEvents($actorModel, $target, $adminRole);
        $this->sendNotifications($actorModel, $target);
    }

    private function ensureActorIsModel(Authenticatable $actor): Model
    {
        if (! $actor instanceof Model) {
            throw new InvalidArgumentException('Actor must be an Eloquent model.');
        }

        return $actor;
    }

    private function performHandover(Authenticatable $actor, Model $actorModel, Model $target, string $slug): void
    {
        $role = $this->lockRoleBySlug($slug);

        $this->authorizeManagement($actor);
        $this->validateTarget($actorModel, $target, $role);
        $this->transferRole($role, $actorModel, $target);
    }

    private function lockRoleBySlug(string $slug): Role
    {
        return Role::query()->forSlug($slug)->lockForUpdate()->first()
            ?? throw new RoleNotFoundException($slug);
    }

    private function authorizeManagement(Authenticatable $actor): void
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        if (! $this->tiers->isOwner($actor)) {
            throw new AuthorizationException;
        }
    }

    private function validateTarget(Model $actor, Model $target, Role $role): void
    {
        $this->ensureTargetIsNotActor($actor, $target);
        $this->ensureTargetDoesNotHoldRole($role, $target);
        $this->ensureTargetHasVerifiedEmail($target);
        $this->ensureTargetIsNotSuspended($target);
    }

    private function ensureTargetIsNotActor(Model $actor, Model $target): void
    {
        if ($this->isSameUser($actor, $target)) {
            throw ValidationException::withMessages([
                'user' => ['You already hold the administrator role.'],
            ]);
        }
    }

    private function ensureTargetDoesNotHoldRole(Role $role, Model $target): void
    {
        if ($this->userHoldsRole($role, $target)) {
            throw ValidationException::withMessages([
                'user' => ['The user already holds the administrator role.'],
            ]);
        }
    }

    private function ensureTargetHasVerifiedEmail(Model $target): void
    {
        if ($this->hasUnverifiedEmail($target)) {
            throw ValidationException::withMessages([
                'user' => ['The user has not verified their email address.'],
            ]);
        }
    }

    private function ensureTargetIsNotSuspended(Model $target): void
    {
        if ($this->isSuspended($target)) {
            throw ValidationException::withMessages([
                'user' => ['The user is suspended.'],
            ]);
        }
    }

    private function isSameUser(Model $actor, Model $target): bool
    {
        return $actor->is($target);
    }

    private function userHoldsRole(Role $role, Model $user): bool
    {
        return $role->users()->whereKey($user->getKey())->exists();
    }

    private function hasUnverifiedEmail(Model $user): bool
    {
        return $user->getAttribute('email_verified_at') === null;
    }

    private function isSuspended(Model $user): bool
    {
        return UserProfile::isUserSuspended($user);
    }

    private function transferRole(Role $role, Model $actor, Model $target): void
    {
        $role->users()->attach($target->getKey());
        $role->users()->detach($actor->getKey());
    }

    private function dispatchEvents(Model $actor, Model $target, string $slug): void
    {
        event(new UserRoleRevoked($actor, $slug, $actor->getAuthIdentifier()));
        event(new UserRoleAssigned($target, $slug, $actor->getAuthIdentifier()));
        event(new AdministratorHandedOver($actor->getAuthIdentifier(), $target->getKey()));
    }

    private function sendNotifications(Model $actor, Model $target): void
    {
        Notification::send($target, new AdministratorRoleReceivedNotification);
        Notification::send($actor, new AdministratorRoleHandedOverNotification);
    }
}
