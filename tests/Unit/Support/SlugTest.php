<?php

declare(strict_types=1);

use Studeo\Identity\Support\Slug;

it('trims and lower-cases a slug', function (string $input, string $expected) {
    expect(Slug::normalize($input))->toBe($expected);
})->with([
    'already normal' => ['content-editor', 'content-editor'],
    'capitals' => ['Admin', 'admin'],
    'all capitals' => ['ADMIN', 'admin'],
    'padded' => ['  editor ', 'editor'],
    'padded with capitals' => [' Copy-Editor ', 'copy-editor'],
    'tab and newline' => ["\teditor\n", 'editor'],
]);

it('does not turn text into a slug', function () {
    expect(Slug::normalize('Content Editor'))->toBe('content editor');
});

it('gives the same result when it is applied twice', function (string $input) {
    expect(Slug::normalize(Slug::normalize($input)))->toBe(Slug::normalize($input));
})->with([
    'capitals' => ['Admin'],
    'padded capitals' => [' ADMIN '],
    'already normal' => ['content-editor'],
]);

it('tells whether a slug is already in the stored form', function (string $input, bool $expected) {
    expect(Slug::isNormalized($input))->toBe($expected);
})->with([
    'normal' => ['content-editor', true],
    'capitals' => ['Admin', false],
    'padded' => [' editor', false],
    'trailing newline' => ["editor\n", false],
    'empty' => ['', true],
]);
