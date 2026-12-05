<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Actions\UpdateRoleAction;
use Studeo\Identity\Data\UpdateRoleInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Policies\AbilityBypass;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Support\Tiers;

beforeEach(function () {
    Tiers::configure();
});

it('lets the owner and the global admin pass every ability that is not an Identity ability', function (string $kind) {
    $user = $kind === 'owner' ? Tiers::owner() : Tiers::globalAdmin();

    foreach (['forum.topics.pin', 'blog.posts.publish', 'app.forum.export', 'export-all', 'forum.added.later'] as $ability) {
        expect(Gate::forUser($user)->allows($ability))->toBeTrue($ability);
    }
})->with(['owner', 'global']);

it('leaves the Identity abilities of a global admin to their policies', function () {
    $global = Tiers::globalAdmin('global-one');
    $peer = Tiers::globalAdmin('global-two');

    expect(Gate::forUser($global)->allows('identity.suspend-user', $peer))->toBeFalse()
        ->and(Gate::forUser($global)->allows('identity.suspend-user', Tiers::user()))->toBeTrue();
});

it('lets a domain admin pass every ability of their domain in both spellings, mapped or not', function () {
    $forumAdmin = Tiers::domainAdmin('forum');

    foreach (['forum.topics.pin', 'app.forum.export', 'forum.added.later.deeply', 'app.forum.added.by.the.host'] as $ability) {
        expect(Gate::forUser($forumAdmin)->allows($ability))->toBeTrue($ability);
    }
});

it('refuses a domain admin every ability of another domain, an ability with no domain and every Identity ability', function () {
    $forumAdmin = Tiers::domainAdmin('forum');

    foreach (['blog.posts.publish', 'cms.pages.edit', 'app.blog.export', 'export-all', 'app.export', 'identity.manage-roles', 'identity.suspend-user', 'forumx.topics.pin'] as $ability) {
        expect(Gate::forUser($forumAdmin)->allows($ability, Tiers::user()))->toBeFalse($ability);
    }
});

it('lets a domain admin of two domains pass the abilities of both', function () {
    $user = Tiers::domainAdmin('forum');
    $user->roles()->attach(Tiers::role('cms-admin', Tier::DomainAdmin, 'cms'));

    expect(Gate::forUser($user)->allows('forum.topics.pin'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('cms.pages.edit'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('blog.posts.publish'))->toBeFalse();
});

it('gives an ordinary role with a domain no more than its mapped abilities', function () {
    $moderator = Tiers::ordinary('forum-mod', 'forum');
    Role::query()->forSlug('forum-mod')->firstOrFail()->syncAbilities(['forum.topics.pin']);

    expect(Gate::forUser($moderator)->allows('forum.topics.pin'))->toBeTrue()
        ->and(Gate::forUser($moderator)->allows('forum.topics.move'))->toBeFalse()
        ->and(Gate::forUser($moderator)->allows('app.forum.export'))->toBeFalse();
});

it('never denies: the bypass answers null for what it does not grant', function () {
    $bypass = app(AbilityBypass::class);

    expect($bypass(Tiers::domainAdmin('forum'), 'blog.posts.publish'))->toBeNull()
        ->and($bypass(Tiers::domainAdmin('forum'), 'identity.manage-roles'))->toBeNull()
        ->and($bypass(Tiers::user(), 'forum.topics.pin'))->toBeNull()
        ->and($bypass(Tiers::domainAdmin('forum'), 'forum.topics.pin'))->toBeTrue();
});

it('forgets a domain admin after the flush when the role is gone', function () {
    $forumAdmin = Tiers::domainAdmin('forum');
    $bypass = app(AbilityBypass::class);

    expect($bypass($forumAdmin, 'forum.topics.pin'))->toBeTrue();

    $forumAdmin->roles()->detach();
    $bypass->flush();

    expect($bypass($forumAdmin, 'forum.topics.pin'))->toBeNull();
});

it('forgets a domain admin when the role is updated to another tier in the same request', function () {
    $forumAdmin = Tiers::domainAdmin('forum');
    $owner = Tiers::owner();

    expect(Gate::forUser($forumAdmin)->allows('forum.topics.pin'))->toBeTrue();

    app(UpdateRoleAction::class)($owner, Role::query()->forSlug('forum-admin')->firstOrFail(), UpdateRoleInput::fromValidated(['name' => 'Forum Admin', 'tier' => 'ordinary']));

    expect(Gate::forUser($forumAdmin)->allows('forum.topics.pin'))->toBeFalse();
});
