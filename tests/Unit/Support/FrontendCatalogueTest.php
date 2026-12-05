<?php

declare(strict_types=1);

use Studeo\Identity\Support\FrontendCatalogue;
use Studeo\Identity\Support\InstalledPackages;

it('lists the two first-party frontends with their package and install command', function () {
    $listed = array_map(
        fn ($frontend): array => [$frontend->key, $frontend->label, $frontend->package, $frontend->installCommand],
        (new FrontendCatalogue)->all(),
    );

    expect($listed)->toBe([
        ['livewire', 'Livewire', 'studeo/identity-livewire', 'identity-livewire:install'],
        ['inertia', 'Inertia with Vue', 'studeo/identity-inertia-vue', 'identity-inertia-vue:install'],
    ]);
});

it('finds a frontend by its key and nothing else', function (string $key) {
    expect((new FrontendCatalogue)->find($key))->toBeNull();
})->with(['an unknown key' => ['vue'], 'none' => ['none'], 'a package name' => ['studeo/identity-livewire'], 'empty' => ['']]);

it('finds a frontend by its key', function () {
    expect((new FrontendCatalogue)->find('inertia')?->package)->toBe('studeo/identity-inertia-vue');
});

it('tells which packages are installed', function () {
    expect((new InstalledPackages)->has('pestphp/pest'))->toBeTrue()
        ->and((new InstalledPackages)->has('no-such/package'))->toBeFalse()
        ->and((new InstalledPackages(['a/b']))->has('a/b'))->toBeTrue()
        ->and((new InstalledPackages(['a/b']))->has('pestphp/pest'))->toBeFalse();
});
