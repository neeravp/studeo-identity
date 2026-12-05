<?php

declare(strict_types=1);

use Studeo\Identity\Actions\RegisterUserAction;
use Studeo\Identity\Data\RegisterUserInput;
use Studeo\Identity\Database\Seeders\IdentityRolesSeeder;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * Runs the test with the default role that the package ships, not the one that the test application sets for the other tests.
 */
function useTheShippedDefaultRole(): void
{
    $shipped = require dirname(__DIR__, 2).'/config/identity.php';

    config()->set('identity.default_role', $shipped['default_role']);
    config()->set('identity.owner_role', $shipped['owner_role']);
}

function registerWithTheShippedDefaultRole(string $email): HostUser
{
    /** @var HostUser $user */
    $user = app(RegisterUserAction::class)(RegisterUserInput::fromValidated([
        'name' => 'New Person',
        'email' => $email,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    return $user->refresh();
}

it('ships identity-user as the default role', function () {
    $shipped = require dirname(__DIR__, 2).'/config/identity.php';

    expect($shipped['default_role'])->toBe('identity-user');
});

it('seeds the shipped default role as an ordinary role without abilities, once', function () {
    /** @var TestCase $this */
    useTheShippedDefaultRole();

    $this->seed(IdentityRolesSeeder::class);
    $this->seed(IdentityRolesSeeder::class);

    $role = Role::where('slug', 'identity-user')->sole();

    expect($role->name)->toBe('Identity User')
        ->and($role->tier)->toBe(Tier::Ordinary)
        ->and($role->domain)->toBeNull()
        ->and($role->abilities)->toHaveCount(0);
});

it('gives a user who registers the shipped default role, which carries no ability', function () {
    /** @var TestCase $this */
    useTheShippedDefaultRole();
    $this->seed(IdentityRolesSeeder::class);

    $user = registerWithTheShippedDefaultRole('first@example.com');

    expect($user->hasRole('identity-user'))->toBeTrue()
        ->and($user->roles()->count())->toBe(1)
        ->and(Role::where('slug', 'identity-user')->sole()->abilities)->toHaveCount(0);
});

it('refuses a registration until the roles are seeded, and creates no user', function () {
    useTheShippedDefaultRole();

    expect(fn () => registerWithTheShippedDefaultRole('unseeded@example.com'))->toThrow(RoleNotFoundException::class)
        ->and(HostUser::where('email', 'unseeded@example.com')->exists())->toBeFalse();
});
