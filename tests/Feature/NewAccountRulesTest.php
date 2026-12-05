<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\CreateAdminAction;
use Studeo\Identity\Actions\CreateUserAction;
use Studeo\Identity\Actions\RegisterUserAction;
use Studeo\Identity\Actions\UpdateAccountDetailsAction;
use Studeo\Identity\Data\CreateAdminInput;
use Studeo\Identity\Data\CreateUserInput;
use Studeo\Identity\Data\RegisterUserInput;
use Studeo\Identity\Data\UpdateAccountDetailsInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

/**
 * @param  callable(): mixed  $call
 * @return list<string>
 */
function failedFieldsOf(callable $call): array
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

it('refuses a registration whose name is empty or longer than 255 characters', function (string $name) {
    $fields = failedFieldsOf(fn () => app(RegisterUserAction::class)(RegisterUserInput::fromValidated([
        'name' => $name,
        'email' => 'alice@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])));

    expect($fields)->toBe(['name'])
        ->and(HostUser::query()->count())->toBe(0);
})->with([
    'an empty name' => [''],
    'a name of 256 characters' => [str_repeat('a', 256)],
]);

it('refuses the first administrator whose name is empty or longer than 255 characters', function (string $name) {
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    $fields = failedFieldsOf(fn () => app(CreateAdminAction::class)(CreateAdminInput::fromValidated([
        'name' => $name,
        'email' => 'admin@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])));

    expect($fields)->toBe(['name'])
        ->and(HostUser::query()->count())->toBe(0);
})->with([
    'an empty name' => [''],
    'a name of 256 characters' => [str_repeat('a', 256)],
]);

it('refuses an invited user whose name is empty or longer than 255 characters', function (string $name) {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $fields = failedFieldsOf(fn () => app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => $name,
        'email' => 'invited@example.com',
        'roles' => [],
    ])));

    expect($fields)->toBe(['name'])
        ->and(HostUser::query()->count())->toBe(1);
})->with([
    'an empty name' => [''],
    'a name of 256 characters' => [str_repeat('a', 256)],
]);

it('refuses a registration whose email is empty, not an address or longer than 255 characters', function (string $email) {
    $fields = failedFieldsOf(fn () => app(RegisterUserAction::class)(RegisterUserInput::fromValidated([
        'name' => 'Alice Doe',
        'email' => $email,
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])));

    expect($fields)->toBe(['email'])
        ->and(HostUser::query()->count())->toBe(0);
})->with([
    'an empty email' => [''],
    'a text that is not an address' => ['not-an-address'],
    'an address of 260 characters' => [str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63).'.com'],
]);

it('accepts the own address together with a new name when the account details are updated', function () {
    $user = HostUser::factory()->create([
        'name' => 'Original Name',
        'email' => 'same@example.com',
        'email_verified_at' => now(),
    ]);

    app(UpdateAccountDetailsAction::class)($user, $user, UpdateAccountDetailsInput::fromValidated([
        'name' => 'Updated Name',
        'email' => 'same@example.com',
    ]));

    expect($user->refresh()->name)->toBe('Updated Name')
        ->and($user->email)->toBe('same@example.com');
});

it('refuses the address of another user when the account details are updated', function () {
    HostUser::factory()->create(['email' => 'taken@example.com']);
    $user = HostUser::factory()->create(['email' => 'mine@example.com']);

    $fields = failedFieldsOf(fn () => app(UpdateAccountDetailsAction::class)($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'taken@example.com',
    ])));

    expect($fields)->toBe(['email']);
});
