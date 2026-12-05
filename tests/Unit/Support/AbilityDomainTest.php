<?php

declare(strict_types=1);

use Studeo\Identity\Support\AbilityDomain;
use Studeo\Identity\Support\Tier;

it('names the domain of an ability: the first segment after an optional app prefix', function (string $ability, ?string $domain) {
    expect(AbilityDomain::of($ability))->toBe($domain);
})->with([
    'a package ability' => ['forum.channel.create', 'forum'],
    'a host ability of a package' => ['app.forum.export', 'forum'],
    'two segments' => ['cms.publish', 'cms'],
    'a name with a hyphen and an underscore' => ['my-shop_x.orders.view', 'my-shop_x'],
    'no segment after the domain' => ['forum', null],
    'the app prefix alone' => ['app.export', null],
    'app is no domain' => ['app.app.export', null],
    'a name without a dot' => ['export-all', null],
    'an Identity ability is no domain' => ['identity.manage-roles', null],
]);

it('ranks the tiers: ordinary below domain admin below global admin', function () {
    expect(Tier::Ordinary->rank())->toBeLessThan(Tier::DomainAdmin->rank())
        ->and(Tier::DomainAdmin->rank())->toBeLessThan(Tier::GlobalAdmin->rank())
        ->and(Tier::from('global_admin'))->toBe(Tier::GlobalAdmin)
        ->and(Tier::from('domain_admin'))->toBe(Tier::DomainAdmin)
        ->and(Tier::from('ordinary'))->toBe(Tier::Ordinary)
        ->and(Tier::tryFrom('owner'))->toBeNull();
});
