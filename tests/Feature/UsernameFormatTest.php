<?php

declare(strict_types=1);

use Studeo\Identity\Support\UsernameFormat;

beforeEach(function () {
    config()->set('identity.username.min_length', 5);
    config()->set('identity.username.max_length', 12);
    config()->set('identity.username.pattern', '/^[a-z0-9_-]+$/');
    config()->set('identity.username.reserved', ['admin', 'support']);
});

it('accepts a lower-case username inside the bounds that matches the pattern', function () {
    $format = new UsernameFormat(config());

    expect($format->isValid('alice_1'))->toBeTrue();
});

it('refuses a username that is shorter than the minimum or longer than the maximum', function (string $candidate) {
    $format = new UsernameFormat(config());

    expect($format->isValid($candidate))->toBeFalse();
})->with([
    'shorter than minimum' => 'user',
    'longer than maximum' => 'user123456789',
]);

it('refuses a username with characters outside the pattern', function (string $candidate) {
    $format = new UsernameFormat(config());

    expect($format->isValid($candidate))->toBeFalse();
})->with([
    'upper case' => 'Alice',
    'a space' => 'ali ce',
    'an at sign' => 'ali@ce',
    'a dot' => 'ali.ce',
    'a non-ASCII letter' => 'alíce',
]);

it('refuses a reserved word in any letter case', function () {
    $format = new UsernameFormat(config());

    expect($format->isReserved('admin'))->toBeTrue()
        ->and($format->isReserved('Admin'))->toBeTrue()
        ->and($format->isReserved('SUPPORT'))->toBeTrue()
        ->and($format->isValid('admin'))->toBeFalse()
        ->and($format->isReserved('alice'))->toBeFalse();
});

it('normalizes by trimming and lower-casing', function () {
    $format = new UsernameFormat(config());

    expect($format->normalize('  Alice_1 '))->toBe('alice_1');
});
