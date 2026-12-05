<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Actions\ListRolesAction;
use Studeo\Identity\Actions\ShowRoleAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Support\Tiers;

beforeEach(function () {
    Tiers::configure();
});

it('has the columns tier and domain on the roles table', function () {
    expect(Schema::hasColumns(Tables::name('roles'), ['tier', 'domain']))->toBeTrue();
});

it('makes a role ordinary with no domain unless told otherwise', function () {
    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);

    expect($role->tier)->toBe(Tier::Ordinary)
        ->and($role->domain)->toBeNull()
        ->and($role->refresh()->tier)->toBe(Tier::Ordinary)
        ->and($role->domain)->toBeNull();
});

it('lets the database default the tier of a row that names none', function () {
    DB::table(Tables::name('roles'))->insert(['name' => 'Raw', 'slug' => 'raw', 'created_at' => now(), 'updated_at' => now()]);

    expect(DB::table(Tables::name('roles'))->where('slug', 'raw')->value('tier'))->toBe('ordinary')
        ->and(Role::query()->forSlug('raw')->firstOrFail()->tier)->toBe(Tier::Ordinary);
});

it('keeps the tier as an enum and the domain as a string', function () {
    $role = Role::create(['name' => 'Forum Admin', 'slug' => 'forum-admin', 'tier' => 'domain_admin', 'domain' => 'forum']);

    expect($role->refresh()->tier)->toBe(Tier::DomainAdmin)
        ->and($role->domain)->toBe('forum');
});

it('lets the factory make a role of each tier', function () {
    expect(Role::factory()->create()->tier)->toBe(Tier::Ordinary)
        ->and(Role::factory()->globalAdmin()->create()->tier)->toBe(Tier::GlobalAdmin)
        ->and(Role::factory()->domainAdmin('forum')->create()->only(['tier', 'domain']))
        ->toBe(['tier' => Tier::DomainAdmin, 'domain' => 'forum']);
});

it('carries the tier and the domain in the role data', function () {
    $owner = Tiers::owner();
    Tiers::role('forum-admin', Tier::DomainAdmin, 'forum');
    Tiers::role('editor');

    $show = app(ShowRoleAction::class);
    $forumAdmin = $show($owner, Role::query()->forSlug('forum-admin')->firstOrFail());
    $editor = $show($owner, Role::query()->forSlug('editor')->firstOrFail());

    expect($forumAdmin->tier)->toBe('domain_admin')
        ->and($forumAdmin->domain)->toBe('forum')
        ->and($editor->tier)->toBe('ordinary')
        ->and($editor->domain)->toBeNull()
        ->and(array_keys($editor->toArray()))->toBe(['slug', 'name', 'description', 'owner', 'tier', 'domain', 'abilities', 'holders']);

    $listed = [];

    foreach (app(ListRolesAction::class)($owner) as $data) {
        $listed[$data->slug] = $data;
    }

    expect($listed['forum-admin']->tier)->toBe('domain_admin')
        ->and($listed['forum-admin']->domain)->toBe('forum');
});
