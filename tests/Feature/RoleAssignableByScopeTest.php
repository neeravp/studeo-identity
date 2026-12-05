<?php

declare(strict_types=1);

use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function assignableByCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function assignableByCreateRole(string $slug, string $name = ''): Role
{
    return Role::firstOrCreate(['slug' => $slug], ['name' => $name !== '' ? $name : ucfirst($slug)]);
}

function assignableByCreateOwner(): HostUser
{
    $owner = assignableByCreateUser();
    assignableByCreateRole('admin', 'Admin')->users()->attach($owner->getKey());

    return $owner;
}

it('returns every role but the owner role for the holder of the owner role', function () {
    $owner = assignableByCreateOwner();
    assignableByCreateRole('editor');
    assignableByCreateRole('author');
    assignableByCreateRole('owner');

    $slugs = Role::query()->assignableBy($owner)->orderBy('slug')->pluck('slug')->all();

    expect($slugs)->toBe(['author', 'editor', 'owner']);
});

it('returns nothing for a user who holds no role and for a user who holds only other roles', function () {
    $userWithNoRole = assignableByCreateUser();
    $userWithRole = assignableByCreateUser();
    assignableByCreateRole('manager')->users()->attach($userWithRole->getKey());
    assignableByCreateRole('editor');

    expect(Role::query()->assignableBy($userWithNoRole)->get())->toBeEmpty()
        ->and(Role::query()->assignableBy($userWithRole)->get())->toBeEmpty();
});

it('follows the owner role named in the configuration', function () {
    config()->set('identity.owner_role', 'site-owner');
    $owner = assignableByCreateUser();
    assignableByCreateRole('site-owner')->users()->attach($owner->getKey());
    $formerOwner = assignableByCreateOwner();
    assignableByCreateRole('editor');

    expect(Role::query()->assignableBy($owner)->orderBy('slug')->pluck('slug')->all())->toBe(['admin', 'editor'])
        ->and(Role::query()->assignableBy($formerOwner)->get())->toBeEmpty();
});

it('composes with a condition on the slug and with an order', function () {
    $owner = assignableByCreateOwner();
    assignableByCreateRole('zebra');
    assignableByCreateRole('apple');
    assignableByCreateRole('banana');

    $ordered = Role::query()->assignableBy($owner)->orderBy('slug')->pluck('slug')->all();
    $single = Role::query()->assignableBy($owner)->where('slug', 'apple')->pluck('slug')->all();

    expect($ordered)->toBe(['apple', 'banana', 'zebra'])
        ->and($single)->toBe(['apple']);
});
