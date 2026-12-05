<?php

declare(strict_types=1);

use Studeo\Identity\Data\EmailChangeData;

it('serializes to the three snake_case keys in order', function () {
    $data = new EmailChangeData(
        oldEmail: 'old@example.com',
        newEmail: 'new@example.com',
        changedAt: '2026-11-06T10:00:00+00:00',
    );

    expect($data->toArray())->toBe([
        'old_email' => 'old@example.com',
        'new_email' => 'new@example.com',
        'changed_at' => '2026-11-06T10:00:00+00:00',
    ]);
});
