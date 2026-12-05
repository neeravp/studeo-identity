<?php

declare(strict_types=1);

use Studeo\Identity\Database\Seeders\IdentityAdminSeeder;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

it('performs no action in the admin seeder when any value is null or an administrator exists', function (mixed $configVal, bool $createAdmin) {
    /** @var TestCase $this */
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);

    if ($createAdmin) {
        $existing = HostUser::factory()->create(['email' => 'existing@example.com']);
        $adminRole->users()->attach($existing->getKey());
    }

    config()->set('identity.initial_admin', $configVal);

    $initialCount = HostUser::count();

    $this->seed(IdentityAdminSeeder::class);

    expect(HostUser::count())->toBe($initialCount);
})->with([
    'a null name' => [['name' => null, 'email' => 'admin@example.com', 'password' => 'ValidPassword123'], false],
    'a null email' => [['name' => 'Admin', 'email' => null, 'password' => 'ValidPassword123'], false],
    'a null password' => [['name' => 'Admin', 'email' => 'admin@example.com', 'password' => null], false],
    'an existing administrator' => [['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'ValidPassword123'], true],
]);

it('creates the administrator from the initial admin configuration in the admin seeder', function () {
    /** @var TestCase $this */
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    config()->set('identity.initial_admin', [
        'name' => 'Initial Admin',
        'email' => 'initial@example.com',
        'password' => 'ValidPassword123',
    ]);

    $this->seed(IdentityAdminSeeder::class);

    $admin = HostUser::where('email', 'initial@example.com')->first();
    expect($admin)->not->toBeNull()
        ->and($admin?->name)->toBe('Initial Admin')
        ->and($admin?->hasRole('admin'))->toBeTrue();
});
