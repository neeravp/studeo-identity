<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Actions\ListAssignableRolesAction;
use Studeo\Identity\Data\AssignableRoleData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Policies\AbilityBypass;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function listAssignableCreateAdmin(string $slug = 'admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function listAssignableCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function listAssignableCreateRole(string $slug, string $name = ''): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => $name !== '' ? $name : ucfirst($slug)]);
}

it('lets any signed-in user ask which roles they may assign', function () {
    $user = listAssignableCreateUser();

    $result = app(ListAssignableRolesAction::class)($user);

    expect($result)->toBe([]);
});

it('refuses an actor who is not an Eloquent model with an authorisation failure', function () {
    $nonModelActor = new class implements Authenticatable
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

    $caught = null;

    try {
        app(ListAssignableRolesAction::class)($nonModelActor);
    } catch (AuthorizationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AuthorizationException::class);
});

it('leaves the ability to the policy and never to the bypass', function () {
    $admin = listAssignableCreateAdmin();

    expect(app(AbilityBypass::class)($admin, 'identity.list-assignable-roles'))->toBeNull();
});

it('lists every role but the owner role for the holder of the owner role, sorted by slug', function () {
    $owner = listAssignableCreateAdmin();
    listAssignableCreateRole('zebra');
    listAssignableCreateRole('apple');
    listAssignableCreateRole('owner');

    $slugs = array_map(fn (AssignableRoleData $data): string => $data->slug, app(ListAssignableRolesAction::class)($owner));

    expect($slugs)->toBe(['apple', 'owner', 'zebra']);
});

it('lists nothing for a user who holds only other roles', function () {
    $user = listAssignableCreateUser();
    listAssignableCreateRole('manager')->users()->attach($user->getKey());
    listAssignableCreateRole('editor');

    expect(app(ListAssignableRolesAction::class)($user))->toBe([]);
});

it('answers the same as the policy for every role', function () {
    $owner = listAssignableCreateAdmin();
    $manager = listAssignableCreateUser();
    listAssignableCreateRole('manager')->users()->attach($manager->getKey());
    $stranger = listAssignableCreateUser();
    $target = listAssignableCreateUser();
    $slugs = ['manager', 'editor', 'author', 'admin'];

    foreach ($slugs as $slug) {
        listAssignableCreateRole($slug);
    }

    foreach (['owner' => $owner, 'manager' => $manager, 'stranger' => $stranger] as $name => $actor) {
        $listed = array_map(fn (AssignableRoleData $data): string => $data->slug, app(ListAssignableRolesAction::class)($actor));

        foreach ($slugs as $slug) {
            $policyAllows = Gate::forUser($actor)->allows('identity.assign-role', [$target, $slug]);

            expect(in_array($slug, $listed, true))->toBe($policyAllows && $slug !== 'admin', "Actor [{$name}] slug [{$slug}]");
        }
    }
});
