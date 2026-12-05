<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\PendingCommand;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

it('creates the first administrator via the identity admin command', function () {
    /** @var TestCase $this */
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    $command = $this->artisan('identity:admin');
    assert($command instanceof PendingCommand);

    $command
        ->expectsQuestion('Name', 'Admin User')
        ->expectsQuestion('Email', 'admin@example.com')
        ->expectsQuestion('Password', 'ValidPassword123')
        ->expectsQuestion('Confirm password', 'ValidPassword123')
        ->assertSuccessful();

    unset($command);

    $admin = HostUser::where('email', 'admin@example.com')->first();
    expect($admin)->not->toBeNull()
        ->and($admin?->name)->toBe('Admin User')
        ->and($admin?->hasRole('admin'))->toBeTrue();
});

it('exits successfully without creating an administrator when an administrator already exists', function () {
    /** @var TestCase $this */
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $existing = HostUser::factory()->create(['email' => 'existing@example.com']);
    $adminRole->users()->attach($existing->getKey());

    $initialCount = HostUser::count();

    $command = $this->artisan('identity:admin');
    assert($command instanceof PendingCommand);

    $command->assertSuccessful();

    unset($command);

    expect(HostUser::count())->toBe($initialCount);
});

it('refuses to run the identity admin command in non-interactive environments', function () {
    /** @var TestCase $this */
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    $command = $this->artisan('identity:admin', ['--no-interaction' => true]);
    assert($command instanceof PendingCommand);

    $command
        ->expectsOutputToContain('requires an interactive terminal')
        ->assertFailed();

    unset($command);

    expect(HostUser::count())->toBe(0);
});

it('tells the operator to run the roles seeder first when the administrator role does not exist', function () {
    /** @var TestCase $this */
    $command = $this->artisan('identity:admin');
    assert($command instanceof PendingCommand);

    $command
        ->expectsQuestion('Name', 'Admin User')
        ->expectsQuestion('Email', 'admin@example.com')
        ->expectsQuestion('Password', 'ValidPassword123')
        ->expectsQuestion('Confirm password', 'ValidPassword123')
        ->expectsOutputToContain('IdentityRolesSeeder')
        ->assertFailed();

    unset($command);

    expect(HostUser::count())->toBe(0);
});

it('shows the validation messages and creates no administrator when the password fails the rules', function () {
    /** @var TestCase $this */
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    $command = $this->artisan('identity:admin');
    assert($command instanceof PendingCommand);

    $command
        ->expectsQuestion('Name', 'Admin User')
        ->expectsQuestion('Email', 'admin@example.com')
        ->expectsQuestion('Password', 'short1')
        ->expectsQuestion('Confirm password', 'short1')
        ->expectsOutputToContain('password')
        ->assertFailed();

    unset($command);

    expect(HostUser::count())->toBe(0);
});

it('accepts no password argument or option in the identity admin command', function () {
    /** @var TestCase $this */
    $command = Artisan::all()['identity:admin'];
    $definition = $command->getDefinition();

    expect($definition->hasArgument('password'))->toBeFalse()
        ->and($definition->hasOption('password'))->toBeFalse();
});
