<?php

declare(strict_types=1);

use Studeo\Identity\Support\OwnerRole;

it('reads the configured owner role', function () {
    config()->set('identity.owner_role', 'site-owner');

    expect(app(OwnerRole::class)->slug())->toBe('site-owner');
});

it('refuses an owner role that is not a non-empty string in lower case', function (mixed $value) {
    config()->set('identity.owner_role', $value);

    expect(fn () => app(OwnerRole::class)->slug())
        ->toThrow(InvalidArgumentException::class, 'identity.owner_role');
})->with([
    'an integer' => 123,
    'an empty string' => '',
    'null' => null,
    'capitals' => 'Admin',
    'spaces around it' => ' admin ',
]);

it('recognises only the slug of the owner role', function () {
    config()->set('identity.owner_role', 'site-owner');

    $owner = app(OwnerRole::class);

    expect($owner->is('site-owner'))->toBeTrue()
        ->and($owner->is('admin'))->toBeFalse()
        ->and($owner->is('editor'))->toBeFalse();
});

it('refuses a configuration that still lists protected roles', function (mixed $value) {
    config()->set('identity.protected_roles', $value);

    expect(fn () => app(OwnerRole::class)->is('admin'))
        ->toThrow(InvalidArgumentException::class, 'identity.protected_roles');
})->with([
    'a list holding the owner role' => [['admin']],
    'an empty list' => [[]],
    'null' => [null],
]);
