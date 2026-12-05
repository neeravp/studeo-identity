<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Actions\ListAssignableRolesAction;
use Studeo\Identity\Actions\ShowAssignmentTargetAction;
use Studeo\Identity\Data\AssignableRoleData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Policies\AbilityBypass;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function assignmentTargetRole(string $slug): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
}

function assignmentTargetUser(string $name = 'Target'): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['name' => $name]);

    return $user;
}

function assignmentTargetHolder(string $slug, string $name = 'Holder'): HostUser
{
    $user = assignmentTargetUser($name);
    assignmentTargetRole($slug)->users()->attach($user->getKey());

    return $user;
}

/**
 * Reads the actor again, as a request does: the first object caches its roles.
 */
function assignmentTargetFresh(HostUser $user): HostUser
{
    /** @var HostUser $fresh */
    $fresh = HostUser::query()->findOrFail($user->getKey());

    return $fresh;
}

it('refuses a user who holds only another role', function () {
    $member = assignmentTargetFresh(assignmentTargetHolder('manager', 'Member'));

    expect(fn () => app(ShowAssignmentTargetAction::class)($member, assignmentTargetUser('Beatrice')))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(ShowAssignmentTargetAction::class)($member, assignmentTargetFresh($member)))
        ->toThrow(AuthorizationException::class);
});

it('refuses a user who holds no role at all', function () {
    expect(fn () => app(ShowAssignmentTargetAction::class)(assignmentTargetUser('Plain'), assignmentTargetUser('Beatrice')))
        ->toThrow(AuthorizationException::class);
});

it('shows the owner every role but the owner role to assign', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin', 'Chief'));
    assignmentTargetRole('editor');
    assignmentTargetRole('writer');
    assignmentTargetRole('owner');

    $result = app(ShowAssignmentTargetAction::class)($admin, assignmentTargetHolder('writer'));

    expect(array_map(fn (AssignableRoleData $role): string => $role->slug, $result->assignable))->toBe(['editor', 'owner', 'writer']);
});

it('shows the administrator every role the target holds, the reserved ones included', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin', 'Chief'));
    $target = assignmentTargetHolder('writer');
    assignmentTargetRole('owner')->users()->attach($target->getKey());
    assignmentTargetRole('secret')->users()->attach($target->getKey());

    $result = app(ShowAssignmentTargetAction::class)($admin, $target);

    expect($result->held)->toBe(['owner', 'secret', 'writer']);
});

it('lets the administrator read themselves, with the administrator role among the roles held', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin', 'Chief'));
    assignmentTargetRole('editor');

    $result = app(ShowAssignmentTargetAction::class)($admin, assignmentTargetFresh($admin));

    expect($result->name)->toBe('Chief')
        ->and($result->held)->toBe(['admin'])
        ->and(array_map(fn (AssignableRoleData $role): string => $role->slug, $result->assignable))->toBe(['editor']);
});

it('lets the administrator read another administrator', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin', 'First'));
    $other = assignmentTargetHolder('admin', 'Second');

    $result = app(ShowAssignmentTargetAction::class)($admin, $other);

    expect($result->name)->toBe('Second')->and($result->held)->toBe(['admin']);
});

it('answers with the roles of the list of assignable roles that the policy allows for this target', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin', 'Chief'));
    assignmentTargetRole('editor');
    assignmentTargetRole('writer');
    $target = assignmentTargetUser();

    foreach ([$admin] as $actor) {
        $shown = array_map(
            fn (AssignableRoleData $role): string => $role->slug,
            app(ShowAssignmentTargetAction::class)($actor, $target)->assignable,
        );
        $listed = array_map(
            fn (AssignableRoleData $role): string => $role->slug,
            app(ListAssignableRolesAction::class)($actor),
        );
        $allowed = array_values(array_filter(
            $listed,
            fn (string $slug): bool => Gate::forUser($actor)->allows('identity.assign-role', [$target, $slug]),
        ));

        expect($shown)->toBe($allowed)->and($shown)->not->toBe([]);
    }
});

it('refuses an actor that is not an Eloquent model', function () {
    $actor = new class implements Authenticatable
    {
        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): mixed
        {
            return 'non-model-id';
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): ?string
        {
            return null;
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return '';
        }
    };

    expect(fn () => app(ShowAssignmentTargetAction::class)($actor, assignmentTargetUser()))
        ->toThrow(AuthorizationException::class);
});

it('leaves the ability to the policy and never to the bypass', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin'));

    expect(app(AbilityBypass::class)($admin, 'identity.show-assignment-target'))->toBeNull();
});

it('serialises as the id, the name, the held roles and the roles that apply', function () {
    $admin = assignmentTargetFresh(assignmentTargetHolder('admin', 'Chief'));
    assignmentTargetRole('editor');
    $target = assignmentTargetHolder('editor', 'Beatrice');

    $json = json_decode((string) json_encode(app(ShowAssignmentTargetAction::class)($admin, $target)), true);

    expect(array_keys($json))->toBe(['id', 'name', 'held', 'assignable'])
        ->and($json['assignable'])->toBe([['slug' => 'editor', 'name' => 'Editor', 'description' => null]]);
});
