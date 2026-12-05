<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\AdminUserAbilitiesData;
use Studeo\Identity\Data\AdminUserListItemData;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\InvitationStatus;
use Studeo\Identity\Support\UserStatus;

/**
 * Describes one user for the administrator: the row of the list and the answer for a single user are made here, so they cannot differ.
 */
final class DescribeUserAction
{
    /**
     * @param  list<string>  $roles
     */
    public function __invoke(Authenticatable $actor, Model $user, ?UserProfile $profile, array $roles): AdminUserListItemData
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $status = $profile?->status() ?? UserStatus::Active;

        return new AdminUserListItemData(
            id: (string) $user->getKey(),
            name: (string) $user->getAttribute('name'),
            username: $profile?->username,
            email: (string) $user->getAttribute('email'),
            emailVerified: $user->getAttribute('email_verified_at') !== null,
            roles: $roles,
            status: $status->value,
            invitationStatus: ($profile?->invitationStatus() ?? InvitationStatus::None)->value,
            createdAt: $this->formatCreatedAt($user),
            can: $this->describeAbilities($actor, $user, $status),
        );
    }

    private function formatCreatedAt(Model $user): ?string
    {
        $createdAt = $user->getAttribute('created_at');

        return $createdAt instanceof CarbonInterface ? $createdAt->toIso8601String() : null;
    }

    private function describeAbilities(Authenticatable $actor, Model $user, UserStatus $status): AdminUserAbilitiesData
    {
        $gate = Gate::forUser($actor);
        $mayManage = $gate->allows('identity.suspend-user', $user);

        return new AdminUserAbilitiesData(
            suspend: $this->isSuspendable($mayManage, $status),
            reinstate: $this->isReinstatable($mayManage, $status),
            delete: $gate->allows('identity.delete-user', $user),
            changeEmail: $gate->allows('identity.change-user-email', $user),
        );
    }

    private function isSuspendable(bool $mayManage, UserStatus $status): bool
    {
        return $mayManage && $status === UserStatus::Active;
    }

    private function isReinstatable(bool $mayManage, UserStatus $status): bool
    {
        return $mayManage && $status === UserStatus::Suspended;
    }
}
