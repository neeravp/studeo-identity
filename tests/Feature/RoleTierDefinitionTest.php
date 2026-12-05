<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\CreateRoleAction;
use Studeo\Identity\Actions\DefineRolesAction;
use Studeo\Identity\Actions\DeleteRoleAction;
use Studeo\Identity\Actions\MapRoleAbilityAction;
use Studeo\Identity\Actions\SyncRoleAbilitiesAction;
use Studeo\Identity\Actions\UnmapRoleAbilityAction;
use Studeo\Identity\Actions\UpdateRoleAction;
use Studeo\Identity\Data\CreateRoleInput;
use Studeo\Identity\Data\RoleDefinitionInput;
use Studeo\Identity\Data\UpdateRoleInput;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Exceptions\UnknownRoleDomainException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\Support\Tiers;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    Tiers::configure();
});

/**
 * @return array<string, string>
 */
function tierRoleBody(string $slug, ?string $tier = null, ?string $domain = null): array
{
    return array_filter(
        ['name' => ucfirst($slug), 'slug' => $slug, 'tier' => $tier, 'domain' => $domain],
        fn (mixed $value): bool => $value !== null,
    );
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function tierPost(TestCase $test, HostUser $actor, array $body): TestResponse
{
    return $test->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of('/identity/admin/roles'), $body);
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function tierPatch(TestCase $test, HostUser $actor, string $slug, array $body): TestResponse
{
    return $test->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()])
        ->patchJson(ApiPath::of("/identity/admin/roles/{$slug}"), $body);
}

it('lets the owner create a role of tier global admin, and several of them', function () {
    /** @var TestCase $this */
    $owner = Tiers::owner();

    $first = tierPost($this, $owner, tierRoleBody('global-one', 'global_admin'));
    $second = tierPost($this, $owner, tierRoleBody('global-two', 'global_admin'));

    $first->assertStatus(201);
    $second->assertStatus(201);
    expect($first->json('tier'))->toBe('global_admin')
        ->and($first->json('domain'))->toBeNull()
        ->and(Role::query()->where('tier', 'global_admin')->count())->toBe(2);
});

it('lets a global admin create an ordinary role and a domain admin role', function () {
    /** @var TestCase $this */
    $global = Tiers::globalAdmin();

    $ordinary = tierPost($this, $global, tierRoleBody('editor'));
    $domain = tierPost($this, $global, tierRoleBody('forum-admin', 'domain_admin', 'forum'));
    $domainOrdinary = tierPost($this, $global, tierRoleBody('forum-mod', 'ordinary', 'forum'));

    $ordinary->assertStatus(201);
    $domain->assertStatus(201);
    $domainOrdinary->assertStatus(201);
    expect($ordinary->json('tier'))->toBe('ordinary')
        ->and($domain->json('tier'))->toBe('domain_admin')
        ->and($domain->json('domain'))->toBe('forum')
        ->and($domainOrdinary->json('domain'))->toBe('forum');
});

it('refuses a global admin the creation of a global admin role, over HTTP and in the action', function () {
    /** @var TestCase $this */
    $global = Tiers::globalAdmin();

    tierPost($this, $global, tierRoleBody('another-global', 'global_admin'))->assertForbidden();

    expect(fn () => app(CreateRoleAction::class)($global, CreateRoleInput::fromValidated(tierRoleBody('another-global', 'global_admin'))))
        ->toThrow(AuthorizationException::class)
        ->and(Role::query()->forSlug('another-global')->exists())->toBeFalse();
});

it('refuses a domain admin and an ordinary holder every role definition route', function (string $kind) {
    /** @var TestCase $this */
    $actor = $kind === 'domain' ? Tiers::domainAdmin('forum') : Tiers::ordinary();
    Tiers::role('target');

    tierPost($this, $actor, tierRoleBody('new-role'))->assertForbidden();
    tierPatch($this, $actor, 'target', ['name' => 'Renamed'])->assertForbidden();
    $this->actingAs($actor)->getJson(ApiPath::of('/identity/admin/roles'))->assertForbidden();
    $this->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/target/abilities'), ['abilities' => []])->assertForbidden();
    $this->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/target'))->assertForbidden();
})->with(['domain admin' => 'domain', 'ordinary' => 'ordinary']);

it('lets a global admin read the roles', function () {
    /** @var TestCase $this */
    $global = Tiers::globalAdmin();

    $this->actingAs($global)->getJson(ApiPath::of('/identity/admin/roles'))->assertOk();
});

it('lets only the owner move a role to the tier global admin or away from it', function () {
    /** @var TestCase $this */
    Tiers::role('editor');
    Tiers::role('boss', Tier::GlobalAdmin);

    tierPatch($this, Tiers::globalAdmin(), 'editor', ['name' => 'Editor', 'tier' => 'global_admin'])->assertForbidden();
    tierPatch($this, Tiers::globalAdmin('global-two'), 'boss', ['name' => 'Boss', 'tier' => 'ordinary'])->assertForbidden();

    expect(Role::query()->forSlug('editor')->firstOrFail()->tier)->toBe(Tier::Ordinary)
        ->and(Role::query()->forSlug('boss')->firstOrFail()->tier)->toBe(Tier::GlobalAdmin);

    $owner = Tiers::owner();
    tierPatch($this, $owner, 'editor', ['name' => 'Editor', 'tier' => 'global_admin'])->assertOk()->assertJsonPath('tier', 'global_admin');
    tierPatch($this, $owner, 'boss', ['name' => 'Boss', 'tier' => 'ordinary'])->assertOk()->assertJsonPath('tier', 'ordinary');
});

it('lets a global admin move a role between ordinary and domain admin', function () {
    /** @var TestCase $this */
    $global = Tiers::globalAdmin();
    Tiers::role('forum-mod', Tier::Ordinary, 'forum');

    tierPatch($this, $global, 'forum-mod', ['name' => 'Mod', 'tier' => 'domain_admin', 'domain' => 'forum'])
        ->assertOk()->assertJsonPath('tier', 'domain_admin');
    tierPatch($this, $global, 'forum-mod', ['name' => 'Mod', 'tier' => 'ordinary'])
        ->assertOk()->assertJsonPath('tier', 'ordinary')->assertJsonPath('domain', 'forum');
});

it('keeps the tier and the domain when an update names neither, and clears the domain when it names null', function () {
    /** @var TestCase $this */
    $owner = Tiers::owner();
    Tiers::role('forum-mod', Tier::Ordinary, 'forum');

    tierPatch($this, $owner, 'forum-mod', ['name' => 'Renamed'])->assertOk()->assertJsonPath('domain', 'forum');
    tierPatch($this, $owner, 'forum-mod', ['name' => 'Renamed', 'domain' => null])->assertOk()->assertJsonPath('domain', null);
});

it('refuses a global admin to edit, delete or map the abilities of a global admin role', function () {
    /** @var TestCase $this */
    Tiers::role('boss', Tier::GlobalAdmin);
    $global = Tiers::globalAdmin('global-two');

    tierPatch($this, $global, 'boss', ['name' => 'Renamed'])->assertForbidden();
    $this->actingAs($global)->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/boss'))->assertForbidden();
    $this->actingAs($global)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/boss/abilities'), ['abilities' => ['blog.posts.publish']])->assertForbidden();

    $role = Role::query()->forSlug('boss')->firstOrFail();
    expect(fn () => app(MapRoleAbilityAction::class)($global, $role, 'blog.posts.publish'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UnmapRoleAbilityAction::class)($global, $role, 'blog.posts.publish'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SyncRoleAbilitiesAction::class)($global, $role, []))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteRoleAction::class)($global, $role))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdateRoleAction::class)($global, $role, UpdateRoleInput::fromValidated(['name' => 'X'])))->toThrow(AuthorizationException::class);
});

it('lets the owner edit, map and delete a global admin role', function () {
    /** @var TestCase $this */
    $owner = Tiers::owner();
    Tiers::role('boss', Tier::GlobalAdmin);

    tierPatch($this, $owner, 'boss', ['name' => 'Renamed'])->assertOk();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/boss/abilities'), ['abilities' => ['blog.posts.publish']])->assertOk();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson(ApiPath::of('/identity/admin/roles/boss'))->assertSuccessful();
});

it('refuses a domain admin role without a domain with an error at the field', function () {
    /** @var TestCase $this */
    $owner = Tiers::owner();

    tierPost($this, $owner, tierRoleBody('forum-admin', 'domain_admin'))->assertStatus(422)->assertJsonValidationErrors(['domain']);
    expect(fn () => app(CreateRoleAction::class)($owner, CreateRoleInput::fromValidated(tierRoleBody('forum-admin', 'domain_admin'))))
        ->toThrow(ValidationException::class);

    Tiers::role('plain');
    tierPatch($this, $owner, 'plain', ['name' => 'Plain', 'tier' => 'domain_admin'])->assertStatus(422)->assertJsonValidationErrors(['domain']);
    Tiers::role('forum-admin', Tier::DomainAdmin, 'forum');
    tierPatch($this, $owner, 'forum-admin', ['name' => 'F', 'domain' => null])->assertStatus(422)->assertJsonValidationErrors(['domain']);
});

it('refuses an unknown tier with an error at the field', function () {
    /** @var TestCase $this */
    tierPost($this, Tiers::owner(), tierRoleBody('editor', 'owner'))->assertStatus(422)->assertJsonValidationErrors(['tier']);
});

it('refuses a domain that the ability catalogue does not contain, and app is no domain', function (string $domain) {
    /** @var TestCase $this */
    $owner = Tiers::owner();

    expect(fn () => app(CreateRoleAction::class)($owner, CreateRoleInput::fromValidated(tierRoleBody('x-admin', 'domain_admin', $domain))))
        ->toThrow(UnknownRoleDomainException::class);
    tierPost($this, $owner, tierRoleBody('x-admin', 'domain_admin', $domain))->assertStatus(422)->assertJsonValidationErrors(['domain']);
    expect(Role::query()->forSlug('x-admin')->exists())->toBeFalse();
})->with(['unknown' => 'training', 'app' => 'app', 'identity' => 'identity']);

it('refuses to set an unknown domain on an existing role', function () {
    /** @var TestCase $this */
    Tiers::role('editor');

    expect(fn () => app(UpdateRoleAction::class)(Tiers::owner(), Role::query()->forSlug('editor')->firstOrFail(), UpdateRoleInput::fromValidated(['name' => 'Editor', 'domain' => 'training'])))
        ->toThrow(UnknownRoleDomainException::class);
});

it('maps to a role with a domain only the abilities of that domain, in both spellings', function () {
    $owner = Tiers::owner();
    $role = Tiers::role('forum-mod', Tier::Ordinary, 'forum');

    app(SyncRoleAbilitiesAction::class)($owner, $role, ['forum.topics.pin', 'app.forum.export']);
    expect($role->refresh()->abilityNames())->toBe(['app.forum.export', 'forum.topics.pin']);

    foreach (['blog.posts.publish', 'export-all'] as $foreign) {
        expect(fn () => app(SyncRoleAbilitiesAction::class)($owner, $role, [$foreign]))->toThrow(AbilityNotMappableException::class)
            ->and(fn () => app(MapRoleAbilityAction::class)($owner, $role, $foreign))->toThrow(AbilityNotMappableException::class);
    }
    expect($role->refresh()->abilityNames())->toBe(['app.forum.export', 'forum.topics.pin']);
});

it('answers 422 at the abilities field when a domain role is given a foreign ability', function () {
    /** @var TestCase $this */
    Tiers::role('forum-mod', Tier::Ordinary, 'forum');

    $this->actingAs(Tiers::owner())->withSession(['auth.password_confirmed_at' => time()])
        ->putJson(ApiPath::of('/identity/admin/roles/forum-mod/abilities'), ['abilities' => ['blog.posts.publish']])
        ->assertStatus(422)->assertJsonValidationErrors(['abilities']);
});

it('maps any ability to a role with no domain', function () {
    $owner = Tiers::owner();
    $role = Tiers::role('everything');

    app(SyncRoleAbilitiesAction::class)($owner, $role, ['forum.topics.pin', 'blog.posts.publish', 'export-all']);

    expect($role->refresh()->abilityNames())->toBe(['blog.posts.publish', 'export-all', 'forum.topics.pin']);
});

it('refuses to set a domain on a role that maps abilities of another domain', function () {
    $owner = Tiers::owner();
    $role = Tiers::role('mixed');
    app(SyncRoleAbilitiesAction::class)($owner, $role, ['forum.topics.pin', 'blog.posts.publish']);

    expect(fn () => app(UpdateRoleAction::class)($owner, $role, UpdateRoleInput::fromValidated(['name' => 'Mixed', 'domain' => 'forum'])))
        ->toThrow(AbilityNotMappableException::class)
        ->and($role->refresh()->domain)->toBeNull();

    app(SyncRoleAbilitiesAction::class)($owner, $role, ['forum.topics.pin', 'app.forum.export']);
    app(UpdateRoleAction::class)($owner, $role, UpdateRoleInput::fromValidated(['name' => 'Mixed', 'domain' => 'forum']));
    expect($role->refresh()->domain)->toBe('forum');
});

it('defines roles with a tier and a domain from a seeder, and ordinary by default', function () {
    app(DefineRolesAction::class)([
        RoleDefinitionInput::fromValidated(['slug' => 'boss', 'name' => 'Boss', 'tier' => 'global_admin']),
        RoleDefinitionInput::fromValidated(['slug' => 'forum-admin', 'name' => 'Forum Admin', 'tier' => 'domain_admin', 'domain' => 'forum', 'abilities' => ['forum.topics.pin']]),
        RoleDefinitionInput::fromValidated(['slug' => 'editor', 'name' => 'Editor']),
    ]);

    $boss = Role::query()->forSlug('boss')->firstOrFail();
    $forumAdmin = Role::query()->forSlug('forum-admin')->firstOrFail();
    $editor = Role::query()->forSlug('editor')->firstOrFail();
    expect($boss->tier)->toBe(Tier::GlobalAdmin)
        ->and($forumAdmin->tier)->toBe(Tier::DomainAdmin)
        ->and($forumAdmin->domain)->toBe('forum')
        ->and($editor->tier)->toBe(Tier::Ordinary);

    app(DefineRolesAction::class)([
        RoleDefinitionInput::fromValidated(['slug' => 'editor', 'name' => 'Editor', 'tier' => 'domain_admin', 'domain' => 'cms']),
    ]);
    expect($editor->refresh()->tier)->toBe(Tier::DomainAdmin)
        ->and($editor->domain)->toBe('cms');
});

it('refuses a definition from a seeder with an unknown domain, a foreign ability or a domain admin without a domain', function (array $definition, string $exception) {
    expect(fn () => app(DefineRolesAction::class)([RoleDefinitionInput::fromValidated($definition + ['slug' => 'x-role', 'name' => 'X'])]))
        ->toThrow($exception)
        ->and(Role::query()->forSlug('x-role')->exists())->toBeFalse();
})->with([
    'unknown domain' => [['tier' => 'domain_admin', 'domain' => 'training'], UnknownRoleDomainException::class],
    'foreign ability' => [['domain' => 'forum', 'abilities' => ['blog.posts.publish']], AbilityNotMappableException::class],
    'domain admin without a domain' => [['tier' => 'domain_admin'], ValidationException::class],
    'unknown tier' => [['tier' => 'owner'], ValidationException::class],
]);

it('keeps no domain when an action is given a blank one', function () {
    $owner = Tiers::owner();

    $created = app(CreateRoleAction::class)($owner, CreateRoleInput::fromValidated(['name' => 'Editor', 'slug' => 'editor', 'domain' => ' ']));
    $role = Tiers::role('forum-mod', Tier::Ordinary, 'forum');
    app(UpdateRoleAction::class)($owner, $role, UpdateRoleInput::fromValidated(['name' => 'Mod', 'domain' => '']));

    expect($created->refresh()->domain)->toBeNull()
        ->and($role->refresh()->domain)->toBeNull();
});
