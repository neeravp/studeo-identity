<?php

declare(strict_types=1);

use Studeo\Identity\Support\Availability;

it('names the six answers with the words that a frontend shows', function () {
    expect(array_map(fn (Availability $case): string => $case->value, Availability::cases()))
        ->toBe(['available', 'unchanged', 'invalid_format', 'reserved', 'taken', 'cooldown']);
});
