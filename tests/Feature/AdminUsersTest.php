<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Studeo\Identity\Actions\AdministratorExistsAction;
use Studeo\Identity\Actions\CreateAdminAction;
use Studeo\Identity\Actions\CreateUserAction;
use Studeo\Identity\Actions\ResendInvitationAction;
use Studeo\Identity\Data\CreateAdminInput;
use Studeo\Identity\Data\CreateUserInput;
use Studeo\Identity\Events\UserInvited;
use Studeo\Identity\Exceptions\AdministratorExistsException;
use Studeo\Identity\Exceptions\InvitationNotPendingException;
use Studeo\Identity\Exceptions\InvitationsUnavailableException;
use Studeo\Identity\Exceptions\OwnerRoleException;
use Studeo\Identity\Exceptions\RoleNotFoundException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Notifications\UserInvitationNotification;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

it('refuses to assign the owner role when creating a user through CreateUserAction', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $action = app(CreateUserAction::class);
    $input = CreateUserInput::fromValidated([
        'name' => 'Invited User',
        'email' => 'invited@example.com',
        'roles' => ['admin'],
    ]);

    expect(fn () => $action($admin, $input))->toThrow(OwnerRoleException::class);
});

it('creates a user with a generated username and unusable random password and sends an invitation notification', function () {
    Notification::fake();

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    Role::create(['name' => 'Member', 'slug' => 'member']);

    $action = app(CreateUserAction::class);
    $input = CreateUserInput::fromValidated([
        'name' => '  Jane Doe  ',
        'email' => '  Jane.Doe@Example.COM  ',
        'roles' => ['member'],
    ]);

    /** @var HostUser $user */
    $user = $action($admin, $input);

    expect($user)->toBeInstanceOf(HostUser::class)
        ->and($user->name)->toBe('Jane Doe')
        ->and($user->email)->toBe('jane.doe@example.com')
        ->and($user->hasRole('member'))->toBeTrue()
        ->and($user->profile)->not->toBeNull()
        ->and($user->profile?->username)->not->toBeEmpty()
        ->and($user->profile?->invited_at)->not->toBeNull()
        ->and($user->profile?->invitation_accepted_at)->toBeNull();

    Notification::assertSentTo($user, UserInvitationNotification::class);
});

it('creates an administrator with the configured admin role through CreateAdminAction', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);

    $action = app(CreateAdminAction::class);
    /** @var HostUser $admin */
    $admin = $action(CreateAdminInput::fromValidated([
        'name' => 'Admin User',
        'email' => 'admin@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    expect($admin)->toBeInstanceOf(HostUser::class)
        ->and($admin->name)->toBe('Admin User')
        ->and($admin->email)->toBe('admin@example.com')
        ->and($admin->hasRole('admin'))->toBeTrue()
        ->and($admin->profile)->not->toBeNull()
        ->and($admin->profile?->invited_at)->toBeNull()
        ->and($admin->email_verified_at)->not->toBeNull();

    $storedPassword = DB::table('users')->where('id', $admin->getKey())->value('password');
    expect($storedPassword)->not->toBe('ValidPassword123')
        ->and(Hash::check('ValidPassword123', (string) $storedPassword))->toBeTrue();
});

it('creates an administrator with a configured admin role that is not named admin', function () {
    config()->set('identity.owner_role', 'site-owner');
    Role::create(['name' => 'Site Owner', 'slug' => 'site-owner']);

    $action = app(CreateAdminAction::class);
    /** @var HostUser $admin */
    $admin = $action(CreateAdminInput::fromValidated([
        'name' => 'Site Owner User',
        'email' => 'site-owner@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    expect($admin->hasRole('site-owner'))->toBeTrue();
});

it('refuses to create an administrator when the configured admin role is empty', function () {
    config()->set('identity.owner_role', '');

    $action = app(CreateAdminAction::class);

    expect(fn () => $action(CreateAdminInput::fromValidated([
        'name' => 'Site Owner User',
        'email' => 'site-owner@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])))->toThrow(InvalidArgumentException::class, 'identity.owner_role');
});

it('tells that an administrator exists only when a user holds the configured admin role', function () {
    config()->set('identity.owner_role', 'site-owner');
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $adminRole->users()->attach(HostUser::factory()->create()->getKey());
    $siteOwnerRole = Role::create(['name' => 'Site Owner', 'slug' => 'site-owner']);

    expect(app(AdministratorExistsAction::class)())->toBeFalse();

    $siteOwnerRole->users()->attach(HostUser::factory()->create()->getKey());

    expect(app(AdministratorExistsAction::class)())->toBeTrue();
});

it('refuses to create an administrator when the password fails the password rules', function () {
    Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $action = app(CreateAdminAction::class);

    expect(fn () => $action(CreateAdminInput::fromValidated([
        'name' => 'Admin User',
        'email' => 'admin@example.com',
        'password' => 'short1',
        'password_confirmation' => 'short1',
    ])))->toThrow(ValidationException::class);
});

it('refuses to create an administrator when the administrator role does not exist', function () {
    $action = app(CreateAdminAction::class);

    expect(fn () => $action(CreateAdminInput::fromValidated([
        'name' => 'Admin User',
        'email' => 'admin@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])))->toThrow(RoleNotFoundException::class);
});

it('refuses to create an administrator when an administrator already exists', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $existing = HostUser::factory()->create(['email' => 'existing@example.com']);
    $adminRole->users()->attach($existing->getKey());

    $action = app(CreateAdminAction::class);

    expect(fn () => $action(CreateAdminInput::fromValidated([
        'name' => 'Second Admin',
        'email' => 'second@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])))->toThrow(AdministratorExistsException::class);
});

it('sets the invitation accepted timestamp when an invited user resets their password', function () {
    /** @var TestCase $this */
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'invited@example.com',
        'roles' => [],
    ]));

    $token = Password::createToken($user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'invited@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertOk();

    $user->refresh();
    expect($user->profile?->invitation_accepted_at)->not->toBeNull();
});

it('permits resending an invitation only while the invitation status is pending', function (string $status) {
    Notification::fake();
    Event::fake([UserInvited::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create(['email' => 'resendtest@example.com']);
    $allocator = app(UserProfileAllocator::class);

    if ($status === 'never_invited') {
        $allocator->allocate($user, null);
    } elseif ($status === 'accepted') {
        $allocator->allocate($user, now()->subDay());
        DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update([
            'invitation_accepted_at' => now(),
        ]);
    }

    $action = app(ResendInvitationAction::class);

    expect(fn () => $action($admin, $user))->toThrow(InvitationNotPendingException::class);

    Notification::assertNothingSent();
    Event::assertNotDispatched(UserInvited::class);
})->with([
    'accepted' => 'accepted',
    'never invited' => 'never_invited',
]);

it('sends a new invitation notification and updates the invited timestamp on resend', function () {
    Notification::fake();

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'resend@example.com',
        'roles' => [],
    ]));

    DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update([
        'invited_at' => now()->subHours(2),
    ]);
    $user->refresh();
    $previousInvitedAt = $user->profile?->invited_at;

    Notification::fake();

    app(ResendInvitationAction::class)($admin, $user);

    $user->refresh();
    expect($user->profile?->invited_at)->not->toBeNull()
        ->and($user->profile?->invited_at?->toIso8601String())->not->toBe($previousInvitedAt?->toIso8601String());

    Notification::assertSentTo($user, UserInvitationNotification::class);
});

it('replaces an expired invitation token upon invitation resend', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $capturedToken = null;
    Notification::fake();

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'expiretest@example.com',
        'roles' => [],
    ]));

    Notification::assertSentTo($user, UserInvitationNotification::class, function ($notification) use (&$capturedToken): bool {
        $capturedToken = $notification->token;

        return true;
    });

    expect($capturedToken)->not->toBeNull();
    expect(Password::tokenExists($user, (string) $capturedToken))->toBeTrue();

    DB::table('password_reset_tokens')->where('email', $user->email)->update([
        'created_at' => now()->subHours(24),
    ]);

    expect(Password::tokenExists($user, (string) $capturedToken))->toBeFalse();

    $newToken = null;
    Notification::fake();

    app(ResendInvitationAction::class)($admin, $user);

    Notification::assertSentTo($user, UserInvitationNotification::class, function ($notification) use (&$newToken): bool {
        $newToken = $notification->token;

        return true;
    });

    expect($newToken)->not->toBeNull();
    expect(Password::tokenExists($user, (string) $newToken))->toBeTrue()
        ->and(Password::tokenExists($user, (string) $capturedToken))->toBeFalse();
});

it('prevents an invited person from signing in with any password before completing invitation reset', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'loginattempt@example.com',
        'roles' => [],
    ]));

    expect(Auth::attempt(['email' => $user->email, 'password' => 'password']))->toBeFalse()
        ->and(Auth::attempt(['email' => $user->email, 'password' => $user->email]))->toBeFalse()
        ->and(Auth::attempt(['email' => $user->email, 'password' => $user->name]))->toBeFalse()
        ->and(Auth::attempt(['email' => $user->email, 'password' => '']))->toBeFalse()
        ->and(Auth::attempt(['email' => $user->email, 'password' => Str::random(64)]))->toBeFalse();
});

it('queues the user invitation notification upon user invitation', function () {
    Notification::fake();

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'queuetest@example.com',
        'roles' => [],
    ]));

    Notification::assertSentTo($user, UserInvitationNotification::class, function (mixed $notification): bool {
        return $notification instanceof ShouldQueue;
    });
});

it('dispatches UserInvited event when a user is invited or resent', function () {
    Event::fake([UserInvited::class]);

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'eventtest@example.com',
        'roles' => [],
    ]));

    Event::assertDispatched(UserInvited::class, function (UserInvited $event) use ($user, $admin): bool {
        return (string) $event->userId === (string) $user->getKey()
            && (string) $event->inviterId === (string) $admin->getAuthIdentifier()
            && $event->isResend === false;
    });

    app(ResendInvitationAction::class)($admin, $user);

    Event::assertDispatched(UserInvited::class, function (UserInvited $event) use ($user, $admin): bool {
        return (string) $event->userId === (string) $user->getKey()
            && (string) $event->inviterId === (string) $admin->getAuthIdentifier()
            && $event->isResend === true;
    });
});

it('marks the invited user email as verified upon password reset acceptance', function () {
    /** @var TestCase $this */
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'verifytest@example.com',
        'roles' => [],
    ]));

    expect($user->email_verified_at)->toBeNull();

    $token = Password::createToken($user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'verifytest@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertOk();

    $user->refresh();
    expect($user->email_verified_at)->not->toBeNull();
});

it('refuses to invite a user when the reset passwords feature is disabled', function () {
    $originalFeatures = config('fortify.features');
    config()->set('fortify.features', [
        Features::registration(),
        Features::emailVerification(),
        Features::updateProfileInformation(),
        Features::updatePasswords(),
    ]);

    try {
        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $admin = HostUser::factory()->create();
        $adminRole->users()->attach($admin->getKey());

        $action = app(CreateUserAction::class);
        $input = CreateUserInput::fromValidated([
            'name' => 'Invited Person',
            'email' => 'noreset@example.com',
            'roles' => [],
        ]);

        expect(fn () => $action($admin, $input))->toThrow(InvitationsUnavailableException::class);
    } finally {
        config()->set('fortify.features', $originalFeatures);
    }
});

it('refuses to resend an invitation when the reset passwords feature is disabled', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $user = HostUser::factory()->create(['email' => 'resendnoreset@example.com']);
    app(UserProfileAllocator::class)->allocate($user, now());

    $originalFeatures = config('fortify.features');
    config()->set('fortify.features', [
        Features::registration(),
        Features::emailVerification(),
        Features::updateProfileInformation(),
        Features::updatePasswords(),
    ]);

    try {
        $action = app(ResendInvitationAction::class);
        expect(fn () => $action($admin, $user))->toThrow(InvitationsUnavailableException::class);
    } finally {
        config()->set('fortify.features', $originalFeatures);
    }
});

it('ignores a password reset of a user who was never invited or who already accepted', function (string $type) {
    /** @var TestCase $this */
    $user = HostUser::factory()->create(['email' => 'ignoretest@example.com']);
    $allocator = app(UserProfileAllocator::class);

    $originalAcceptedAt = null;
    if ($type === 'never_invited') {
        $allocator->allocate($user, null);
    } else {
        $allocator->allocate($user, now()->subDays(2));
        $originalAcceptedAt = now()->subDay()->startOfSecond();
        DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update([
            'invitation_accepted_at' => $originalAcceptedAt,
        ]);
    }

    $token = Password::createToken($user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'ignoretest@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertOk();

    $user->refresh();
    if ($type === 'never_invited') {
        expect($user->profile?->invitation_accepted_at)->toBeNull();
    } else {
        expect($user->profile?->invitation_accepted_at?->toIso8601String())->toBe($originalAcceptedAt?->toIso8601String());
    }
})->with([
    'never invited' => 'never_invited',
    'already accepted' => 'already_accepted',
]);

it('denies inviting a user to an actor who does not hold the administrator role', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $nonAdmin = HostUser::factory()->create();

    $action = app(CreateUserAction::class);
    $input = CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'denied@example.com',
        'roles' => [],
    ]);

    expect(fn () => $action($nonAdmin, $input))->toThrow(AuthorizationException::class);
});

it('denies resending an invitation to an actor who does not hold the administrator role', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $nonAdmin = HostUser::factory()->create();
    $user = HostUser::factory()->create();
    app(UserProfileAllocator::class)->allocate($user, now());

    $action = app(ResendInvitationAction::class);

    expect(fn () => $action($nonAdmin, $user))->toThrow(AuthorizationException::class);
});

it('refuses to invite a user with an unknown role slug through CreateUserAction', function () {
    Notification::fake();

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $action = app(CreateUserAction::class);
    $input = CreateUserInput::fromValidated([
        'name' => 'Unknown Role User',
        'email' => 'unknownrole@example.com',
        'roles' => ['nonexistent-role'],
    ]);

    expect(fn () => $action($admin, $input))->toThrow(RoleNotFoundException::class);

    expect(HostUser::where('email', 'unknownrole@example.com')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('refuses to invite a user with a duplicate email through CreateUserAction', function () {
    Notification::fake();

    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    HostUser::factory()->create(['email' => 'duplicate@example.com']);

    $action = app(CreateUserAction::class);
    $input = CreateUserInput::fromValidated([
        'name' => 'Duplicate User',
        'email' => 'duplicate@example.com',
        'roles' => [],
    ]);

    $thrown = false;
    try {
        $action($admin, $input);
    } catch (ValidationException $e) {
        $thrown = true;
        expect($e->errors())->toHaveKey('email');
    }

    expect($thrown)->toBeTrue();

    expect(HostUser::where('email', 'duplicate@example.com')->count())->toBe(1);
    Notification::assertNothingSent();
});

it('attaches a role once when the same role slug is listed twice', function () {
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    $memberRole = Role::create(['name' => 'Member', 'slug' => 'member']);

    $action = app(CreateUserAction::class);
    $input = CreateUserInput::fromValidated([
        'name' => 'Duplicate Slug User',
        'email' => 'dupslug@example.com',
        'roles' => ['member', 'member'],
    ]);

    /** @var HostUser $user */
    $user = $action($admin, $input);

    expect($user->hasRole('member'))->toBeTrue()
        ->and($user->roles()->count())->toBe(1);
});

it('keeps the earlier email verification time when an invited user resets their password', function () {
    /** @var TestCase $this */
    $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
    $admin = HostUser::factory()->create();
    $adminRole->users()->attach($admin->getKey());

    /** @var HostUser $user */
    $user = app(CreateUserAction::class)($admin, CreateUserInput::fromValidated([
        'name' => 'Invited Person',
        'email' => 'verifiedyesterday@example.com',
        'roles' => [],
    ]));

    $yesterday = now()->subDay()->startOfSecond();
    $user->forceFill(['email_verified_at' => $yesterday])->save();

    $token = Password::createToken($user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'verifiedyesterday@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertOk();

    $user->refresh();
    expect($user->profile?->invitation_accepted_at)->not->toBeNull()
        ->and($user->email_verified_at?->toIso8601String())->toBe($yesterday->toIso8601String());
});
