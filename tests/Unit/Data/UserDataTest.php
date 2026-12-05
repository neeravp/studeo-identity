<?php

declare(strict_types=1);

use Studeo\Identity\Data\PendingEmailData;
use Studeo\Identity\Data\UserData;

it('serializes to the fourteen snake_case keys', function () {
    $data = new UserData(
        id: '123',
        name: 'Jane Doe',
        username: 'janedoe',
        email: 'jane@example.com',
        emailVerified: true,
        twoFactorEnabled: false,
        hasPasskeys: true,
        roles: ['author'],
        bio: 'Author bio',
        phone: '+1234567890',
        avatar: 'https://example.com/avatar.png',
        avatarSrcset: null,
        timezone: 'UTC',
        pendingEmail: new PendingEmailData('new@example.com', true, '2026-11-07T10:00:00+00:00'),
    );

    expect($data->toArray())->toBe([
        'id' => '123',
        'name' => 'Jane Doe',
        'username' => 'janedoe',
        'email' => 'jane@example.com',
        'email_verified' => true,
        'two_factor_enabled' => false,
        'has_passkeys' => true,
        'roles' => ['author'],
        'bio' => 'Author bio',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/avatar.png',
        'avatar_srcset' => null,
        'timezone' => 'UTC',
        'pending_email' => [
            'address' => 'new@example.com',
            'confirmed' => true,
            'applies_at' => '2026-11-07T10:00:00+00:00',
        ],
    ]);
});

it('serializes the roles as a list of slugs and the flags as booleans', function () {
    $data = new UserData(
        id: '123',
        name: 'Jane Doe',
        username: 'janedoe',
        email: 'jane@example.com',
        emailVerified: false,
        twoFactorEnabled: true,
        hasPasskeys: false,
        roles: ['author', 'editor'],
        bio: null,
        phone: null,
        avatar: null,
        avatarSrcset: null,
        timezone: null,
        pendingEmail: null,
    );

    $array = $data->toArray();

    expect($array['roles'])->toBe(['author', 'editor'])
        ->and($array['email_verified'])->toBeFalse()
        ->and($array['two_factor_enabled'])->toBeTrue()
        ->and($array['has_passkeys'])->toBeFalse();
});
