<?php

declare(strict_types=1);

use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\Tiers;

beforeEach(function () {
    Tiers::configure();
});

function tierUserOf(string $kind): HostUser
{
    return match ($kind) {
        'owner' => Tiers::owner(),
        'global' => Tiers::globalAdmin(),
        'domain' => Tiers::domainAdmin('forum'),
        'ordinary' => Tiers::ordinary(),
        'none' => Tiers::user(),
        default => throw new InvalidArgumentException("Unknown kind [{$kind}]"),
    };
}

it('ranks a user by the highest tier among the roles held', function (string $kind, int $rank) {
    expect(app(RoleHierarchy::class)->rank(tierUserOf($kind)))->toBe($rank);
})->with([
    'owner' => ['owner', 3],
    'global admin' => ['global', 2],
    'domain admin' => ['domain', 1],
    'ordinary role only' => ['ordinary', 0],
    'no role' => ['none', 0],
]);

it('ranks a user with several roles by the highest', function () {
    $user = Tiers::ordinary('editor');
    $user->roles()->attach(Tiers::role('forum-admin', Tier::DomainAdmin, 'forum'));
    $user->roles()->attach(Tiers::role('global-admin', Tier::GlobalAdmin));

    expect(app(RoleHierarchy::class)->rank($user))->toBe(2);
});

it('manages a user only when the highest tier of the target is strictly below the actor', function (string $actor, string $target, bool $manages) {
    expect(app(RoleHierarchy::class)->manages(tierUserOf($actor), tierUserOf($target)))->toBe($manages);
})->with([
    'owner over global' => ['owner', 'global', true],
    'owner over domain' => ['owner', 'domain', true],
    'owner over ordinary' => ['owner', 'ordinary', true],
    'global over domain' => ['global', 'domain', true],
    'global over ordinary' => ['global', 'ordinary', true],
    'global over none' => ['global', 'none', true],
    'domain over ordinary' => ['domain', 'ordinary', true],
    'domain over none' => ['domain', 'none', true],
    'global over global (peer)' => ['global', 'global', false],
    'global over owner' => ['global', 'owner', false],
    'domain over domain (peer)' => ['domain', 'domain', false],
    'domain over global' => ['domain', 'global', false],
    'ordinary over none (peer)' => ['ordinary', 'none', false],
    'none over none (peer)' => ['none', 'none', false],
]);

it('lets two Global Admin roles exist and holders of different ones are peers', function () {
    $first = Tiers::globalAdmin('global-one');
    $second = Tiers::globalAdmin('global-two');

    expect(app(RoleHierarchy::class)->manages($first, $second))->toBeFalse()
        ->and(app(RoleHierarchy::class)->manages($second, $first))->toBeFalse();
});

it('names the domains of a domain admin', function () {
    $user = Tiers::domainAdmin('forum');
    $user->roles()->attach(Tiers::role('cms-admin', Tier::DomainAdmin, 'cms'));
    $user->roles()->attach(Tiers::role('plain'));

    expect(app(RoleHierarchy::class)->domainsOf($user))->toBe(['cms', 'forum'])
        ->and(app(RoleHierarchy::class)->domainsOf(Tiers::globalAdmin()))->toBe([])
        ->and(app(RoleHierarchy::class)->domainsOf(Tiers::ordinary('forum-mod', 'forum')))->toBe([]);
});

it('lets only the owner and a global admin define roles, and only below their own tier', function (string $actor, string $tier, bool $may) {
    expect(app(RoleHierarchy::class)->mayDefine(tierUserOf($actor), Tier::from($tier)))->toBe($may);
})->with([
    'owner global' => ['owner', 'global_admin', true],
    'owner domain' => ['owner', 'domain_admin', true],
    'owner ordinary' => ['owner', 'ordinary', true],
    'global global' => ['global', 'global_admin', false],
    'global domain' => ['global', 'domain_admin', true],
    'global ordinary' => ['global', 'ordinary', true],
    'domain ordinary' => ['domain', 'ordinary', false],
    'domain domain' => ['domain', 'domain_admin', false],
    'ordinary ordinary' => ['ordinary', 'ordinary', false],
    'none ordinary' => ['none', 'ordinary', false],
]);
