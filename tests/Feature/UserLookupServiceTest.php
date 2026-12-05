<?php

declare(strict_types=1);

use Studeo\Identity\Contracts\UserLookupContract;
use Studeo\Identity\Data\AuthorData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Services\UserLookupService;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function userLookupCreateUser(
    string $name = 'User',
    string $username = 'user_name',
    ?string $avatar = null,
    bool $suspended = false,
): HostUser {
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['name' => $name]);

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => $username,
        'avatar' => $avatar,
        'suspended_at' => $suspended ? '2026-01-01 12:00:00' : null,
    ]);

    return $user;
}

it('resolves the contract to the service', function () {
    expect(app(UserLookupContract::class))->toBeInstanceOf(UserLookupService::class);
});

it('finds the author of a user with the name, the username and the avatar and never an email address', function () {
    $user = userLookupCreateUser('Alice Smith', 'alice_author', 'https://example.com/avatar.png');
    $service = app(UserLookupContract::class);
    $author = $service->findAuthor((string) $user->getKey());

    expect($author)->not->toBeNull();
    assert($author instanceof AuthorData);
    expect($author->id)->toBe((string) $user->getKey())
        ->and($author->name)->toBe('Alice Smith')
        ->and($author->username)->toBe('alice_author')
        ->and($author->avatar)->toBe('https://example.com/avatar.png')
        ->and($author->toArray())->toBe([
            'id' => (string) $user->getKey(),
            'name' => 'Alice Smith',
            'username' => 'alice_author',
            'avatar' => 'https://example.com/avatar.png',
            'avatar_srcset' => null,
        ])
        ->and(array_keys($author->toArray()))->toBe(['id', 'name', 'username', 'avatar', 'avatar_srcset'])
        ->and($author->toArray())->not->toHaveKey('email');
});

it('answers null for an unknown id and for a key that is not valid for the user model', function (int|string $invalidKey) {
    $service = app(UserLookupContract::class);

    expect($service->findAuthor($invalidKey))->toBeNull();
})->with([
    'unknown numeric id' => 999999,
    'not a valid key string' => 'not-a-key',
]);

it('answers null for a user without a profile row', function () {
    $user = HostUser::factory()->create();
    $service = app(UserLookupContract::class);

    expect($service->findAuthor((string) $user->getKey()))->toBeNull();
});

it('still finds the author of a suspended user by id', function () {
    $user = userLookupCreateUser('Bob', 'bob_suspended', null, true);
    $service = app(UserLookupContract::class);
    $author = $service->findAuthor((string) $user->getKey());

    expect($author)->not->toBeNull();
    assert($author instanceof AuthorData);
    expect($author->username)->toBe('bob_suspended');
});

it('finds an author by username in lower case and without surrounding spaces', function () {
    $user = userLookupCreateUser('Alice', 'alice_1');
    $service = app(UserLookupContract::class);
    $author = $service->findAuthorByUsername('  Alice_1 ');

    expect($author)->not->toBeNull();
    assert($author instanceof AuthorData);
    expect($author->id)->toBe((string) $user->getKey())
        ->and($author->username)->toBe('alice_1');
});

it('answers null for an unknown username', function () {
    $service = app(UserLookupContract::class);

    expect($service->findAuthorByUsername('nonexistent_user'))->toBeNull();
});

it('answers null for a suspended user by username', function () {
    userLookupCreateUser('Bob', 'bob_suspended_user', null, true);
    $service = app(UserLookupContract::class);

    expect($service->findAuthorByUsername('bob_suspended_user'))->toBeNull();
});

it('answers null for a deleted user by id and by username', function () {
    $user = userLookupCreateUser('Charlie', 'charlie_deleted');
    $userId = (string) $user->getKey();
    $username = 'charlie_deleted';
    $service = app(UserLookupContract::class);

    expect($service->findAuthor($userId))->not->toBeNull()
        ->and($service->findAuthorByUsername($username))->not->toBeNull();

    $user->delete();

    expect($service->findAuthor($userId))->toBeNull()
        ->and($service->findAuthorByUsername($username))->toBeNull();
});

it('tells whether a user holds a role', function () {
    $user = userLookupCreateUser('Dave', 'dave_roles');
    $role = Role::query()->create(['name' => 'Editor', 'slug' => 'editor']);
    Role::query()->create(['name' => 'Reviewer', 'slug' => 'reviewer']);
    $role->users()->attach($user->getKey());

    $service = app(UserLookupContract::class);

    expect($service->hasRole($user->getKey(), 'editor'))->toBeTrue()
        ->and($service->hasRole($user->getKey(), 'reviewer'))->toBeFalse()
        ->and($service->hasRole($user->getKey(), 'unknown-slug'))->toBeFalse()
        ->and($service->hasRole($user->getKey(), ''))->toBeFalse()
        ->and($service->hasRole(999999, 'editor'))->toBeFalse();
});
