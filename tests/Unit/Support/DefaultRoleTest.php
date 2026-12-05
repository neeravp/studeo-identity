<?php

declare(strict_types=1);

use Studeo\Identity\Support\DefaultRole;

it('reads no default role when none is configured', function () {
    config()->set('identity.default_role', null);

    expect(app(DefaultRole::class)->slug())->toBeNull();
});

it('reads the configured default role slug', function () {
    config()->set('identity.default_role', 'member');

    expect(app(DefaultRole::class)->slug())->toBe('member');
});

it('refuses a default role value that is not null or a role slug', function (mixed $value) {
    config()->set('identity.default_role', $value);

    expect(fn () => app(DefaultRole::class)->slug())
        ->toThrow(InvalidArgumentException::class, 'identity.default_role');
})->with([
    'an integer' => 123,
    'an empty string' => '',
    'an array' => [['member']],
    'capitals' => 'Member',
    'spaces around it' => ' member',
]);
