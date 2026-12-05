<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\AssignableRoleData;
use Studeo\Identity\Data\AssignmentTargetData;
use Studeo\Identity\Models\Role;

/**
 * Describes the user whose roles an actor may change: the name, the roles the actor may assign and the roles the user holds.
 * The administrator sees every role the user holds; any other actor sees only the held roles that actor could assign.
 */
final class ShowAssignmentTargetAction
{
    public function __construct(
        private ListAssignableRolesAction $listAssignableRoles,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user): AssignmentTargetData
    {
        Gate::forUser($actor)->authorize('identity.show-assignment-target', $user);

        $assignable = ($this->listAssignableRoles)($actor);

        return new AssignmentTargetData(
            id: (string) $user->getKey(),
            name: (string) $user->getAttribute('name'),
            held: $this->rolesToShow($actor, $user, $assignable),
            assignable: $assignable,
        );
    }

    /**
     * @param  list<AssignableRoleData>  $assignable
     * @return list<string>
     */
    private function rolesToShow(Authenticatable $actor, Model $user, array $assignable): array
    {
        $held = Role::slugsHeldBy($user);

        if (Gate::forUser($actor)->allows('identity.manage-roles')) {
            return $held;
        }

        $applicable = array_map(fn (AssignableRoleData $role): string => $role->slug, $assignable);

        return array_values(array_intersect($held, $applicable));
    }
}
