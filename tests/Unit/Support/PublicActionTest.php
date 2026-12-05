<?php

declare(strict_types=1);

use Studeo\Identity\Support\PublicAction;

it('stores the reason when provided a valid string', function () {
    $attribute = new PublicAction('Initial registration before authentication');

    expect($attribute->reason)->toBe('Initial registration before authentication');
});

it('throws InvalidArgumentException naming the attribute when reason is empty', function () {
    expect(fn () => new PublicAction(''))
        ->toThrow(InvalidArgumentException::class, 'PublicAction');
});

it('throws InvalidArgumentException naming the attribute when reason is only whitespace', function () {
    expect(fn () => new PublicAction("   \t\n  "))
        ->toThrow(InvalidArgumentException::class, 'PublicAction');
});
