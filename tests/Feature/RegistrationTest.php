<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\RegisterUserAction;
use Studeo\Identity\Data\RegisterUserInput;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Exceptions\OwnerDefaultRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUserWithoutPasswordCast;

it('registers a new user with valid name email and password and creates a profile', function () {
    $action = app(RegisterUserAction::class);
    $input = RegisterUserInput::fromValidated([
        'name' => 'Alice Doe',
        'email' => 'alice@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]);

    /** @var HostUser $user */
    $user = $action($input);

    expect($user)->toBeInstanceOf(HostUser::class)
        ->and($user->name)->toBe('Alice Doe')
        ->and($user->email)->toBe('alice@example.com')
        ->and(Hash::check('ValidPassword123', $user->getAuthPassword()))->toBeTrue()
        ->and($user->profile)->toBeInstanceOf(UserProfile::class)
        ->and($user->profile?->username)->not->toBeEmpty();

    expect(DB::table('users')->where('email', 'alice@example.com')->exists())->toBeTrue();
    expect(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->exists())->toBeTrue();
});

it('trims and lowercases email on registration preventing case-variant duplicate accounts', function () {
    $action = app(RegisterUserAction::class);

    /** @var HostUser $user */
    $user = $action(RegisterUserInput::fromValidated([
        'name' => '  Alice Doe  ',
        'email' => '  Alice.Doe@Example.COM  ',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    expect($user->name)->toBe('Alice Doe')
        ->and($user->email)->toBe('alice.doe@example.com');

    expect(DB::table('users')->where('email', 'alice.doe@example.com')->exists())->toBeTrue();

    expect(fn () => $action(RegisterUserInput::fromValidated([
        'name' => 'Alice Clone',
        'email' => 'ALICE.DOE@EXAMPLE.COM',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])))->toThrow(ValidationException::class);
});

it('rejects registration when the password fails default password rules', function () {
    $action = app(RegisterUserAction::class);

    $errors = null;
    try {
        $action(RegisterUserInput::fromValidated([
            'name' => 'Bob',
            'email' => 'bob@example.com',
            'password' => 'short1',
            'password_confirmation' => 'short1',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('password');
});

it('ignores any role provided in the registration request payload', function () {
    Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $action = app(RegisterUserAction::class);

    /** @var HostUser $user */
    $user = $action(RegisterUserInput::fromValidated([
        'name' => 'Charlie',
        'email' => 'charlie@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
        'role' => 'admin',
    ]));

    expect($user->roles()->count())->toBe(0);
});

it('rejects registration when the password confirmation differs', function () {
    $action = app(RegisterUserAction::class);

    $errors = null;
    try {
        $action(RegisterUserInput::fromValidated([
            'name' => 'Dana',
            'email' => 'dana@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'DifferentPassword123',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('password');
});

it('enables the uncompromised password check by default', function () {
    $config = require __DIR__.'/../../config/identity.php';

    expect($config['password']['uncompromised'])->toBeTrue()
        ->and($config['password']['uncompromised_threshold'])->toBe(0)
        ->and($config['password']['uncompromised_timeout'])->toBe(3);
});

it('answers with a validation error when two registrations race for one email address', function () {
    $action = app(RegisterUserAction::class);
    $email = 'racing@example.com';

    $listener = function (HostUser $user) use ($email) {
        HostUser::withoutEvents(function () use ($email) {
            HostUser::create([
                'name' => 'Competitor',
                'email' => $email,
                'password' => 'secret123456',
            ]);
        });
    };

    HostUser::creating($listener);

    $errors = null;
    try {
        $action(RegisterUserInput::fromValidated([
            'name' => 'Racing User',
            'email' => $email,
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    } finally {
        HostUser::getEventDispatcher()?->forget('eloquent.creating: '.HostUser::class);
    }

    expect($errors)->toHaveKey('email');
});

it('stores a hash of the password when the host user model does not hash passwords itself', function () {
    $originalModel = config('identity.user_model');
    config()->set('identity.user_model', HostUserWithoutPasswordCast::class);

    try {
        $action = app(RegisterUserAction::class);
        $user = $action(RegisterUserInput::fromValidated([
            'name' => 'No Cast User',
            'email' => 'nocast@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ]));

        $storedPassword = (string) DB::table($user->getTable())
            ->where($user->getKeyName(), $user->getKey())
            ->value('password');

        expect($storedPassword)->not->toBe('ValidPassword123')
            ->and(Hash::check('ValidPassword123', $storedPassword))->toBeTrue();
    } finally {
        config()->set('identity.user_model', $originalModel);
    }
});

it('gives a new user no role when no default role is configured', function () {
    config()->set('identity.default_role', null);
    $action = app(RegisterUserAction::class);

    /** @var HostUser $user */
    $user = $action(RegisterUserInput::fromValidated([
        'name' => 'No Default Role User',
        'email' => 'nodefault@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    expect($user->roles()->count())->toBe(0);
});

it('assigns the configured default role to a new user and fires a UserRoleAssigned event', function () {
    Event::fake([UserRoleAssigned::class]);

    Role::create(['name' => 'Member', 'slug' => 'member']);
    config()->set('identity.default_role', 'member');

    $action = app(RegisterUserAction::class);

    /** @var HostUser $user */
    $user = $action(RegisterUserInput::fromValidated([
        'name' => 'Member User',
        'email' => 'member@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    $user->refresh();
    expect($user->hasRole('member'))->toBeTrue();

    Event::assertDispatched(UserRoleAssigned::class, fn (UserRoleAssigned $event): bool => $event->user->is($user) && $event->roleSlug === 'member');
});

it('ignores a role in the registration payload when a default role is configured', function () {
    Role::create(['name' => 'Admin', 'slug' => 'admin']);
    Role::create(['name' => 'Member', 'slug' => 'member']);
    config()->set('identity.default_role', 'member');

    $action = app(RegisterUserAction::class);

    /** @var HostUser $user */
    $user = $action(RegisterUserInput::fromValidated([
        'name' => 'Payload Role User',
        'email' => 'payloadrole@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
        'role' => 'admin',
    ]));

    $user->refresh();
    expect($user->hasRole('member'))->toBeTrue()
        ->and($user->hasRole('admin'))->toBeFalse()
        ->and($user->roles()->count())->toBe(1);
});

it('refuses registration and creates no user when the default role does not exist', function () {
    config()->set('identity.default_role', 'nonexistent');

    $action = app(RegisterUserAction::class);

    expect(fn () => $action(RegisterUserInput::fromValidated([
        'name' => 'Missing Role User',
        'email' => 'missingrole@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])))->toThrow(RoleNotFoundException::class);

    expect(HostUser::where('email', 'missingrole@example.com')->exists())->toBeFalse();
});

it('refuses registration and creates no user when the default role is the owner role', function () {
    Role::create(['name' => 'Admin', 'slug' => 'admin']);
    config()->set('identity.default_role', 'admin');

    $action = app(RegisterUserAction::class);

    expect(fn () => $action(RegisterUserInput::fromValidated([
        'name' => 'Protected Role User',
        'email' => 'protectedrole@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])))->toThrow(OwnerDefaultRoleException::class);

    expect(HostUser::where('email', 'protectedrole@example.com')->exists())->toBeFalse();
});
