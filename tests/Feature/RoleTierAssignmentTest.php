<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Studeo\Identity\Actions\AssignRoleAction;
use Studeo\Identity\Actions\CreateUserAction;
use Studeo\Identity\Actions\HandOverAdministratorAction;
use Studeo\Identity\Actions\ListAssignableRolesAction;
use Studeo\Identity\Actions\RevokeRoleAction;
use Studeo\Identity\Actions\ShowAssignmentTargetAction;
use Studeo\Identity\Actions\SyncRolesAction;
use Studeo\Identity\Data\CreateUserInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\Support\Tiers;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    Tiers::configure();
    Tiers::role('global-two', Tier::GlobalAdmin);
    Tiers::role('forum-admin', Tier::DomainAdmin, 'forum');
    Tiers::role('cms-admin', Tier::DomainAdmin, 'cms');
    Tiers::role('forum-mod', Tier::Ordinary, 'forum');
    Tiers::role('cms-mod', Tier::Ordinary, 'cms');
    Tiers::role('plain');
});

function tierActor(string $kind): HostUser
{
    return match ($kind) {
        'owner' => Tiers::owner(),
        'global' => Tiers::globalAdmin('global-one'),
        'forum' => Tiers::domainAdmin('forum'),
        'cms' => Tiers::domainAdmin('cms'),
        'ordinary' => Tiers::ordinary('plain'),
        'none' => Tiers::user(),
        default => throw new InvalidArgumentException("Unknown kind [{$kind}]"),
    };
}

/**
 * @return list<string>
 */
function tierAssignable(HostUser $actor): array
{
    $slugs = [];

    foreach (Role::query()->assignableBy($actor)->orderBy('slug')->get() as $role) {
        $slugs[] = $role->slug;
    }

    return $slugs;
}

it('lists the roles each tier may give', function (string $actor, array $expected) {
    expect(tierAssignable(tierActor($actor)))->toBe($expected);
})->with([
    'owner: every role but the owner role' => ['owner', ['cms-admin', 'cms-mod', 'forum-admin', 'forum-mod', 'global-two', 'plain']],
    'global admin: domain admin and ordinary roles, of every domain' => ['global', ['cms-admin', 'cms-mod', 'forum-admin', 'forum-mod', 'plain']],
    'forum domain admin: the ordinary roles of the forum' => ['forum', ['forum-mod']],
    'cms domain admin: the ordinary roles of the cms' => ['cms', ['cms-mod']],
    'ordinary holder: none' => ['ordinary', []],
    'no role: none' => ['none', []],
]);

it('lists the ordinary roles of every domain of a domain admin who holds two domain admin roles', function () {
    $actor = Tiers::domainAdmin('forum');
    $actor->roles()->attach(Role::query()->forSlug('cms-admin')->firstOrFail());

    expect(tierAssignable($actor))->toBe(['cms-mod', 'forum-mod']);
});

it('decides each row of the table of who may give which role, to an ordinary user', function (string $actor, string $role, bool $allowed) {
    $target = Tiers::user();

    expect(Gate::forUser(tierActor($actor))->allows('identity.assign-role', [$target, $role]))->toBe($allowed);
})->with([
    'owner gives a global admin role' => ['owner', 'global-two', true],
    'owner gives a domain admin role' => ['owner', 'forum-admin', true],
    'owner gives an ordinary domain role' => ['owner', 'forum-mod', true],
    'owner gives an ordinary role' => ['owner', 'plain', true],
    'owner gives the owner role (the route refuses it in its middleware)' => ['owner', 'admin', true],
    'global gives a global admin role' => ['global', 'global-two', false],
    'global gives the owner role' => ['global', 'admin', false],
    'global gives a domain admin role' => ['global', 'forum-admin', true],
    'global gives an ordinary domain role' => ['global', 'cms-mod', true],
    'global gives an ordinary role of no domain' => ['global', 'plain', true],
    'forum admin gives a forum role' => ['forum', 'forum-mod', true],
    'forum admin gives a cms role' => ['forum', 'cms-mod', false],
    'forum admin gives a role of no domain' => ['forum', 'plain', false],
    'forum admin gives a domain admin role of the forum' => ['forum', 'forum-admin', false],
    'forum admin gives a global admin role' => ['forum', 'global-two', false],
    'forum admin gives the owner role' => ['forum', 'admin', false],
    'ordinary holder gives anything' => ['ordinary', 'plain', false],
    'no role gives anything' => ['none', 'forum-mod', false],
    'a slug that names no role, for a global admin' => ['global', 'nonexistent', false],
]);

it('decides which target each tier may manage', function (string $actor, string $target, bool $allowed) {
    $targetUser = $target === 'self' ? null : tierActor($target);
    $actorUser = tierActor($actor);
    $targetUser ??= $actorUser;
    $slug = $actor === 'owner' || $actor === 'global' ? 'plain' : 'forum-mod';

    expect(Gate::forUser($actorUser)->allows('identity.assign-role', [$targetUser, $slug]))->toBe($allowed);
})->with([
    'owner over a global admin' => ['owner', 'global', true],
    'owner over a domain admin' => ['owner', 'forum', true],
    'owner over themselves' => ['owner', 'self', true],
    'global over a domain admin' => ['global', 'forum', true],
    'global over an ordinary user' => ['global', 'none', true],
    'global over a global admin' => ['global', 'global', false],
    'global over the owner' => ['global', 'owner', false],
    'global over themselves' => ['global', 'self', false],
    'forum admin over an ordinary user' => ['forum', 'none', true],
    'forum admin over a holder of an ordinary role' => ['forum', 'ordinary', true],
    'forum admin over another domain admin' => ['forum', 'cms', false],
    'forum admin over a global admin' => ['forum', 'global', false],
    'forum admin over the owner' => ['forum', 'owner', false],
    'forum admin over themselves' => ['forum', 'self', false],
]);

it('lets a domain admin assign and revoke the roles of their domain over HTTP, and refuses the others', function () {
    /** @var TestCase $this */
    $forumAdmin = Tiers::domainAdmin('forum');
    $target = Tiers::user();
    $confirmed = ['auth.password_confirmed_at' => time()];

    $this->actingAs($forumAdmin)->withSession($confirmed)->putJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/forum-mod"))->assertNoContent();
    expect($target->refresh()->hasRole('forum-mod'))->toBeTrue();

    $this->actingAs($forumAdmin)->withSession($confirmed)->putJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/cms-mod"))->assertForbidden();
    $this->actingAs($forumAdmin)->withSession($confirmed)->putJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/forum-admin"))->assertForbidden();

    $this->actingAs($forumAdmin)->withSession($confirmed)->deleteJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/forum-mod"))->assertNoContent();
    expect($target->refresh()->hasRole('forum-mod'))->toBeFalse();
});

it('refuses a domain admin to revoke a role of another domain', function () {
    /** @var TestCase $this */
    $target = Tiers::ordinary('cms-mod', 'cms');

    $this->actingAs(Tiers::domainAdmin('forum'))->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/cms-mod"))->assertForbidden();

    expect($target->refresh()->hasRole('cms-mod'))->toBeTrue();
});

it('lets the owner give the global admin role and refuses a global admin to', function () {
    /** @var TestCase $this */
    $target = Tiers::user();
    $confirmed = ['auth.password_confirmed_at' => time()];

    $this->actingAs(Tiers::globalAdmin('global-one'))->withSession($confirmed)->putJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/global-two"))->assertForbidden();
    $this->actingAs(Tiers::owner())->withSession($confirmed)->putJson(ApiPath::of("/identity/users/{$target->getKey()}/roles/global-two"))->assertNoContent();

    expect($target->refresh()->hasRole('global-two'))->toBeTrue();
});

it('answers the assignable roles route by tier', function (string $actor, array $expected) {
    /** @var TestCase $this */
    $response = $this->actingAs(tierActor($actor))->getJson(ApiPath::of('/identity/assignable-roles'));

    $response->assertOk();
    $slugs = Arr::pluck($response->json(), 'slug');
    sort($slugs);

    expect($slugs)->toBe($expected);
})->with([
    'owner' => ['owner', ['cms-admin', 'cms-mod', 'forum-admin', 'forum-mod', 'global-two', 'plain']],
    'global admin: no global admin role' => ['global', ['cms-admin', 'cms-mod', 'forum-admin', 'forum-mod', 'plain']],
    'forum admin' => ['forum', ['forum-mod']],
    'ordinary holder' => ['ordinary', []],
]);

it('lets a global admin read a user strictly below, and refuses a peer and the owner', function () {
    $global = Tiers::globalAdmin('global-one');
    $show = app(ShowAssignmentTargetAction::class);
    $domainAdmin = Tiers::domainAdmin('forum');
    $ordinary = Tiers::ordinary('plain');

    expect($show($global, $domainAdmin)->held)->toBe(['forum-admin'])
        ->and($show($global, $ordinary)->held)->toBe(['plain']);
    expect(fn () => $show($global, Tiers::globalAdmin('global-two')))->toThrow(AuthorizationException::class)
        ->and(fn () => $show($global, Tiers::owner()))->toThrow(AuthorizationException::class);
});

it('lets a domain admin read an ordinary user and see only the held roles of their domain', function () {
    $forumAdmin = Tiers::domainAdmin('forum');
    $target = Tiers::ordinary('forum-mod', 'forum');
    $target->roles()->attach(Role::query()->forSlug('cms-mod')->firstOrFail());
    $target->roles()->attach(Role::query()->forSlug('plain')->firstOrFail());
    $show = app(ShowAssignmentTargetAction::class);

    $data = $show($forumAdmin, $target);

    expect($data->held)->toBe(['forum-mod'])
        ->and(collect($data->assignable)->pluck('slug')->all())->toBe(['forum-mod']);
    expect(fn () => $show($forumAdmin, Tiers::domainAdmin('cms')))->toThrow(AuthorizationException::class)
        ->and(fn () => $show($forumAdmin, Tiers::globalAdmin('global-one')))->toThrow(AuthorizationException::class)
        ->and(fn () => $show($forumAdmin, $forumAdmin))->toThrow(AuthorizationException::class);
});

it('lets the owner read every user and see every held role', function () {
    $owner = Tiers::owner();
    $target = Tiers::globalAdmin('global-one');
    $target->roles()->attach(Role::query()->forSlug('cms-mod')->firstOrFail());

    expect(app(ShowAssignmentTargetAction::class)($owner, $target)->held)->toBe(['cms-mod', 'global-one'])
        ->and(app(ShowAssignmentTargetAction::class)($owner, $owner)->held)->toBe(['admin']);
});

it('refuses an ordinary holder and a user with no role to read a target', function () {
    $target = Tiers::user();

    expect(fn () => app(ShowAssignmentTargetAction::class)(tierActor('ordinary'), $target))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ShowAssignmentTargetAction::class)(tierActor('none'), $target))->toThrow(AuthorizationException::class);
});

it('refuses a domain admin to assign a role to a peer, and a global admin to assign to a global admin, in the action', function () {
    $forumAdmin = Tiers::domainAdmin('forum');
    $peer = Tiers::domainAdmin('cms');
    $global = Tiers::globalAdmin('global-one');
    $otherGlobal = Tiers::globalAdmin('global-two');

    expect(fn () => app(AssignRoleAction::class)($forumAdmin, $peer, 'forum-mod'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(AssignRoleAction::class)($global, $otherGlobal, 'plain'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RevokeRoleAction::class)($global, $otherGlobal, 'global-two'))->toThrow(AuthorizationException::class);
});

it('lets a global admin invite a user with a domain admin role and refuses a global admin role', function () {
    Notification::fake();
    $global = Tiers::globalAdmin('global-one');

    $user = app(CreateUserAction::class)($global, CreateUserInput::fromValidated(['name' => 'Ann', 'email' => 'ann@example.test', 'roles' => ['forum-admin', 'plain']]));

    expect(HostUser::query()->where('email', 'ann@example.test')->firstOrFail()->hasRole('forum-admin'))->toBeTrue()
        ->and($user->getKey())->not->toBeNull();
    expect(fn () => app(CreateUserAction::class)($global, CreateUserInput::fromValidated(['name' => 'Bob', 'email' => 'bob@example.test', 'roles' => ['global-two']])))
        ->toThrow(AuthorizationException::class)
        ->and(HostUser::query()->where('email', 'bob@example.test')->exists())->toBeFalse();
});

it('refuses a domain admin to invite a user', function () {
    Notification::fake();

    expect(fn () => app(CreateUserAction::class)(Tiers::domainAdmin('forum'), CreateUserInput::fromValidated(['name' => 'Ann', 'email' => 'ann@example.test', 'roles' => []])))
        ->toThrow(AuthorizationException::class);
});

it('refuses a global admin to sync the roles of a global admin or to give a global admin role', function () {
    $global = Tiers::globalAdmin('global-one');
    $plain = Tiers::user();

    expect(fn () => app(SyncRolesAction::class)($global, Tiers::globalAdmin('global-two'), ['plain']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SyncRolesAction::class)($global, $plain, ['global-two']))->toThrow(AuthorizationException::class);

    app(SyncRolesAction::class)($global, $plain, ['forum-admin', 'plain']);
    expect($plain->refresh()->hasRole('forum-admin'))->toBeTrue();
});

it('lets only the owner hand the owner role over', function () {
    Notification::fake();
    Tiers::owner();
    $global = Tiers::globalAdmin('global-one');
    $target = Tiers::user();

    expect(fn () => app(HandOverAdministratorAction::class)($global, $target))->toThrow(AuthorizationException::class)
        ->and($target->refresh()->hasRole('admin'))->toBeFalse();
});

it('lists the same roles in the action as the scope names, for every tier', function (string $actor) {
    $user = tierActor($actor);
    $listed = array_map(fn ($role): string => $role->slug, app(ListAssignableRolesAction::class)($user));

    expect($listed)->toBe(tierAssignable($user));
})->with(['owner', 'global', 'forum', 'cms', 'ordinary', 'none']);

it('refuses a global admin to sync the roles of the owner', function () {
    $global = Tiers::globalAdmin('global-one');
    $owner = Tiers::owner();

    expect(fn () => app(SyncRolesAction::class)($global, $owner, ['plain']))->toThrow(AuthorizationException::class)
        ->and($owner->refresh()->hasRole('plain'))->toBeFalse();
});
