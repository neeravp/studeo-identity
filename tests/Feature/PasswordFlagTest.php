<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Studeo\Identity\Actions\ChangePasswordAction;
use Studeo\Identity\Actions\CreateAdminAction;
use Studeo\Identity\Actions\RegisterUserAction;
use Studeo\Identity\Actions\ResetPasswordAction;
use Studeo\Identity\Data\ChangePasswordInput;
use Studeo\Identity\Data\CreateAdminInput;
use Studeo\Identity\Data\RegisterUserInput;
use Studeo\Identity\Data\ResetPasswordInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function breachServiceDown(): void
{
    config()->set('identity.password.uncompromised', true);
    Http::fake(fn () => Http::response('', 500));
}

function breachServiceClean(): void
{
    config()->set('identity.password.uncompromised', true);
    Http::fake(fn () => Http::response('0000000000000000000000000000000000A:1'));
}

function profileOf(Model $user): UserProfile
{
    return UserProfile::query()->forUser($user)->firstOrFail();
}

/**
 * @return array<string, Closure(): Model>
 */
function passwordSetters(): array
{
    return [
        'registration' => fn () => app(RegisterUserAction::class)(RegisterUserInput::fromValidated([
            'name' => 'Alice Doe',
            'email' => 'alice@example.com',
            'password' => 'ValidPassword123',
            'password_confirmation' => 'ValidPassword123',
        ])),
        'administrator creation' => function () {
            Role::create(['name' => 'Admin', 'slug' => 'admin']);

            return app(CreateAdminAction::class)(CreateAdminInput::fromValidated([
                'name' => 'Admin Doe',
                'email' => 'admin@example.com',
                'password' => 'ValidPassword123',
                'password_confirmation' => 'ValidPassword123',
            ]));
        },
        'password change' => function () {
            $user = HostUser::factory()->create(['password' => Hash::make('CurrentValidPassword123')]);
            $user->profile()->create(['username' => 'changer']);

            app(ChangePasswordAction::class)($user, $user, ChangePasswordInput::fromValidated([
                'current_password' => 'CurrentValidPassword123',
                'password' => 'ValidPassword123',
                'password_confirmation' => 'ValidPassword123',
            ]));

            return $user;
        },
        'password reset' => function () {
            $user = HostUser::factory()->create();
            $user->profile()->create(['username' => 'resetter']);

            app(ResetPasswordAction::class)($user, ResetPasswordInput::fromValidated([
                'password' => 'ValidPassword123',
                'password_confirmation' => 'ValidPassword123',
            ]));

            return $user;
        },
    ];
}

it('marks the account when the breach check could not run while the password was set', function (Closure $set) {
    breachServiceDown();

    $profile = profileOf($set());

    expect($profile->password_unchecked_at)->not->toBeNull()
        ->and($profile->password_change_required_at)->toBeNull();
})->with(passwordSetters());

it('leaves the account unmarked when the breach check answered', function (Closure $set) {
    breachServiceClean();

    $profile = profileOf($set());

    expect($profile->password_unchecked_at)->toBeNull()
        ->and($profile->password_change_required_at)->toBeNull();
})->with(passwordSetters());

it('leaves the account unmarked when the breach check is switched off', function (Closure $set) {
    config()->set('identity.password.uncompromised', false);
    Http::fake(fn () => Http::response('', 500));

    expect(profileOf($set())->password_unchecked_at)->toBeNull();
    Http::assertNothingSent();
})->with(passwordSetters());

it('clears both flags when a later password change gets a clean answer', function () {
    breachServiceClean();
    $user = passwordSetters()['password change']();
    assert($user instanceof HostUser);
    UserProfile::query()->forUser($user)->update([
        'password_unchecked_at' => now(),
        'password_change_required_at' => now(),
    ]);

    app(ChangePasswordAction::class)($user, $user, ChangePasswordInput::fromValidated([
        'current_password' => 'ValidPassword123',
        'password' => 'AnotherValidPassword123',
        'password_confirmation' => 'AnotherValidPassword123',
    ]));

    $profile = profileOf($user);
    expect($profile->password_unchecked_at)->toBeNull()
        ->and($profile->password_change_required_at)->toBeNull();
});

it('clears the required change when the new password is set while the service is down', function () {
    breachServiceDown();
    $user = passwordSetters()['password change']();
    assert($user instanceof HostUser);
    UserProfile::query()->forUser($user)->update(['password_change_required_at' => now()]);

    app(ChangePasswordAction::class)($user, $user, ChangePasswordInput::fromValidated([
        'current_password' => 'ValidPassword123',
        'password' => 'AnotherValidPassword123',
        'password_confirmation' => 'AnotherValidPassword123',
    ]));

    $profile = profileOf($user);
    expect($profile->password_change_required_at)->toBeNull()
        ->and($profile->password_unchecked_at)->not->toBeNull();
});

it('creates the profile of a host user that has none when the check could not run', function () {
    breachServiceDown();
    $user = HostUser::factory()->create(['password' => Hash::make('CurrentValidPassword123')]);

    expect(UserProfile::query()->forUser($user)->exists())->toBeFalse();

    app(ChangePasswordAction::class)($user, $user, ChangePasswordInput::fromValidated([
        'current_password' => 'CurrentValidPassword123',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    expect(profileOf($user)->password_unchecked_at)->not->toBeNull();
});

it('creates no profile for a host user that has none when the check answered', function () {
    breachServiceClean();
    $user = HostUser::factory()->create(['password' => Hash::make('CurrentValidPassword123')]);

    app(ChangePasswordAction::class)($user, $user, ChangePasswordInput::fromValidated([
        'current_password' => 'CurrentValidPassword123',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));

    expect(UserProfile::query()->forUser($user)->exists())->toBeFalse();
});
