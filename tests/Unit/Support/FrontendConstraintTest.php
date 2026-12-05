<?php

declare(strict_types=1);

use Studeo\Identity\Support\FrontendConstraint;

it('requires a tagged version as the caret form of its major and minor', function (string $version, string $constraint) {
    expect((new FrontendConstraint)->forVersion($version))->toBe($constraint);
})->with([
    'a 0.x tag' => ['0.1.3', '^0.1'],
    'a tag with a prefix' => ['v1.4.0', '^1.4'],
    'a major release' => ['2.0.0', '^2.0'],
]);

it('requires anything that is not a plain tag as @dev', function (string $version) {
    expect((new FrontendConstraint)->forVersion($version))->toBe('@dev');
})->with([
    'a branch' => ['dev-main'],
    'a branch alias' => ['0.1.x-dev'],
    'a pre-release' => ['1.0.0-rc1'],
    'nothing known' => [''],
]);

it('uses the version it was given for the installed Identity', function () {
    expect((new FrontendConstraint('0.2.9'))->forInstalledIdentity())->toBe('^0.2');
});
