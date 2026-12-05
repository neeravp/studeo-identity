<?php

declare(strict_types=1);

use Studeo\Identity\Database\Seeders\IdentityRolesSeeder;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\TestCase;

it('creates the configured administrator role by slug', function () {
    /** @var TestCase $this */
    config()->set('identity.owner_role', 'admin');
    config()->set('identity.default_role', null);

    $this->seed(IdentityRolesSeeder::class);

    expect(Role::where('slug', 'admin')->exists())->toBeTrue()
        ->and(Role::where('slug', 'admin')->value('name'))->toBe('Admin');
});

it('creates the configured administrator role under a slug that is not admin', function () {
    /** @var TestCase $this */
    config()->set('identity.owner_role', 'site-owner');
    config()->set('identity.default_role', null);

    $this->seed(IdentityRolesSeeder::class);

    expect(Role::where('slug', 'site-owner')->value('name'))->toBe('Site Owner')
        ->and(Role::where('slug', 'admin')->exists())->toBeFalse();
});

it('creates the configured default role when one is set', function () {
    /** @var TestCase $this */
    config()->set('identity.owner_role', 'admin');
    config()->set('identity.default_role', 'member');

    $this->seed(IdentityRolesSeeder::class);

    expect(Role::where('slug', 'member')->exists())->toBeTrue()
        ->and(Role::where('slug', 'member')->value('name'))->toBe('Member');
});

it('creates no default role when none is configured', function () {
    /** @var TestCase $this */
    config()->set('identity.owner_role', 'admin');
    config()->set('identity.default_role', null);

    $this->seed(IdentityRolesSeeder::class);

    expect(Role::count())->toBe(1)
        ->and(Role::where('slug', 'admin')->exists())->toBeTrue();
});

it('changes nothing when the seeder runs twice or a role already exists', function () {
    /** @var TestCase $this */
    Role::create(['name' => 'Custom Admin Name', 'slug' => 'admin']);
    config()->set('identity.owner_role', 'admin');
    config()->set('identity.default_role', 'member');

    $this->seed(IdentityRolesSeeder::class);
    $this->seed(IdentityRolesSeeder::class);

    expect(Role::where('slug', 'admin')->value('name'))->toBe('Custom Admin Name')
        ->and(Role::where('slug', 'member')->count())->toBe(1);
});

it('refuses an administrator role that is not a role slug', function (mixed $value) {
    /** @var TestCase $this */
    config()->set('identity.owner_role', $value);

    expect(fn () => $this->seed(IdentityRolesSeeder::class))
        ->toThrow(InvalidArgumentException::class, 'identity.owner_role');
})->with([
    'an integer' => 123,
    'an empty string' => '',
    'null' => null,
    'capitals' => 'Admin',
    'spaces around it' => ' admin ',
]);
