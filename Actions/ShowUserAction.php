<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\AdminUserListItemData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;

final class ShowUserAction
{
    public function __construct(
        private DescribeUserAction $describer,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user): AdminUserListItemData
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $profile = UserProfile::keyedByUser([$user->getKey()])[(string) $user->getKey()] ?? null;

        return ($this->describer)($actor, $user, $profile, Role::slugsHeldBy($user));
    }
}
