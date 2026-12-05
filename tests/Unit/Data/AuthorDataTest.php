<?php

declare(strict_types=1);

use Studeo\Identity\Data\AuthorData;

it('serializes to the four snake_case keys', function () {
    $data = new AuthorData(
        id: '123',
        name: 'Jane Doe',
        username: 'janedoe',
        avatar: 'https://example.com/avatar.png',
        avatarSrcset: null,
    );

    expect($data->toArray())->toBe([
        'id' => '123',
        'name' => 'Jane Doe',
        'username' => 'janedoe',
        'avatar' => 'https://example.com/avatar.png',
        'avatar_srcset' => null,
    ]);
});

it('allows a missing avatar', function () {
    $data = new AuthorData(
        id: '123',
        name: 'Jane Doe',
        username: 'janedoe',
        avatar: null,
        avatarSrcset: null,
    );

    expect($data->toArray())->toBe([
        'id' => '123',
        'name' => 'Jane Doe',
        'username' => 'janedoe',
        'avatar' => null,
        'avatar_srcset' => null,
    ]);
});

it('never carries an email address, a phone number or a role list', function () {
    $reflection = new ReflectionClass(AuthorData::class);
    $properties = array_map(
        fn (ReflectionProperty $property) => $property->getName(),
        $reflection->getProperties(ReflectionProperty::IS_PUBLIC),
    );

    expect($properties)->toBe(['id', 'name', 'username', 'avatar', 'avatarSrcset']);
});
