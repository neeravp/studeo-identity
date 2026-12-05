<?php

declare(strict_types=1);

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Mockery;
use Studeo\Identity\Actions\ReinstateUserAction;
use Studeo\Identity\Actions\SuspendUserAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\PasswordResetTokens;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);

    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
});

function resetTokenTestAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function resetTokenTestUser(string $email): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => $email,
        'password' => Hash::make('OldPassword123'),
    ]);

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'reset_token_'.$user->getKey(),
    ]);

    return $user;
}

function resetTokenTestStoredPassword(HostUser $user): string
{
    return (string) DB::table($user->getTable())
        ->where($user->getKeyName(), $user->getKey())
        ->value('password');
}

it('deletes the reset token row of the user and keeps the row of another user', function () {
    /** @var TestCase $this */
    $first = resetTokenTestUser('first@example.com');
    $second = resetTokenTestUser('second@example.com');

    Password::createToken($first);
    Password::createToken($second);

    app(PasswordResetTokens::class)->deleteFor($first);

    expect(DB::table('password_reset_tokens')->where('email', $first->email)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $second->email)->exists())->toBeTrue();
});

it('does nothing when the reset token table does not exist', function () {
    /** @var TestCase $this */
    $user = resetTokenTestUser('notable@example.com');
    $configured = config('fortify.passwords');
    $name = is_string($configured) && $configured !== '' ? $configured : (string) config('auth.defaults.passwords');
    config()->set("auth.passwords.{$name}.table", 'missing_reset_tokens');

    $thrown = null;

    try {
        app(PasswordResetTokens::class)->deleteFor($user);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect(Schema::hasTable('missing_reset_tokens'))->toBeFalse()
        ->and($thrown?->getMessage())->toBeNull();
});

it('deletes the cached reset token when the broker keeps tokens in the cache', function () {
    /** @var TestCase $this */
    $configuredName = config('fortify.passwords');
    $name = is_string($configuredName) && $configuredName !== '' ? $configuredName : (string) config('auth.defaults.passwords');
    $originalConfig = config("auth.passwords.{$name}");

    try {
        config()->set("auth.passwords.{$name}", [
            'provider' => 'users',
            'driver' => 'cache',
            'store' => 'array',
            'expire' => 60,
            'throttle' => 0,
            'table' => 'missing_reset_tokens',
        ]);
        app()->forgetInstance('auth.password');
        Password::clearResolvedInstance('auth.password');

        $user = resetTokenTestUser('cached@example.com');
        $token = Password::createToken($user);

        expect(Password::tokenExists($user, $token))->toBeTrue();

        app(PasswordResetTokens::class)->deleteFor($user);

        expect(Password::tokenExists($user, $token))->toBeFalse();
    } finally {
        config()->set("auth.passwords.{$name}", $originalConfig);
        app()->forgetInstance('auth.password');
        Password::clearResolvedInstance('auth.password');
    }
});

it('deletes the reset token of a user when the user is suspended', function () {
    /** @var TestCase $this */
    $admin = resetTokenTestAdmin();
    $user = resetTokenTestUser('suspended_token@example.com');
    $second = resetTokenTestUser('kept_token@example.com');

    Password::createToken($user);
    Password::createToken($second);

    app(SuspendUserAction::class)($admin, $user);

    expect(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $second->email)->exists())->toBeTrue();
});

it('answers a reset with a token requested before the suspension as an invalid token after the reinstatement', function () {
    /** @var TestCase $this */
    Event::fake([PasswordReset::class]);

    $admin = resetTokenTestAdmin();
    $user = resetTokenTestUser('reinstated_token@example.com');
    $token = Password::createToken($user);

    app(SuspendUserAction::class)($admin, $user);
    app(ReinstateUserAction::class)($admin, $user);

    $response = $this->postJson('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
    expect(Hash::check('OldPassword123', resetTokenTestStoredPassword($user)))->toBeTrue();
    Event::assertNotDispatched(PasswordReset::class);
});

it('ignores suspended profiles when accepting invitations on password reset', function (bool $suspended) {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email_verified_at' => null,
    ]);
    app(UserProfileAllocator::class)->allocate($user, now()->subDay());

    if ($suspended) {
        DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update([
            'suspended_at' => now(),
        ]);
    }

    event(new PasswordReset($user));

    $profile = DB::table('identity_user_profiles')->where('user_id', $user->getKey())->first();
    $userFresh = DB::table($user->getTable())->where($user->getKeyName(), $user->getKey())->first();

    if ($suspended) {
        expect($profile?->invitation_accepted_at)->toBeNull()
            ->and($userFresh?->email_verified_at)->toBeNull();
    } else {
        expect($profile?->invitation_accepted_at)->not->toBeNull()
            ->and($userFresh?->email_verified_at)->not->toBeNull();
    }
})->with([
    'a suspended invited user is left unchanged' => true,
    'an invited user who is not suspended is accepted' => false,
]);

it('answers 422 with an error under user when an administrator resends the invitation of a suspended user', function () {
    /** @var TestCase $this */
    Notification::fake();

    $admin = resetTokenTestAdmin();
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'invited_suspended_resend@example.com']);
    app(UserProfileAllocator::class)->allocate($user, now()->subDay());
    DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update(['suspended_at' => now()]);
    $invitedAt = DB::table('identity_user_profiles')->where('user_id', $user->getKey())->value('invited_at');

    $response = $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(ApiPath::of("/identity/admin/users/{$user->getKey()}/invitation"));

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['user']);

    Notification::assertNothingSent();
    expect(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->value('invited_at'))->toBe($invitedAt);
});

it('throws when the password broker cannot delete a reset token', function () {
    /** @var TestCase $this */
    $user = resetTokenTestUser('broker_refusal@example.com');

    $broker = Mockery::mock(PasswordBroker::class);
    $manager = new class($broker)
    {
        public function __construct(private object $broker) {}

        public function broker(?string $name = null): object
        {
            return $this->broker;
        }
    };

    app()->instance('auth.password', $manager);
    Password::clearResolvedInstance('auth.password');

    try {
        expect(fn () => app(PasswordResetTokens::class)->deleteFor($user))
            ->toThrow(LogicException::class, 'The password broker cannot delete a reset token.');
    } finally {
        app()->forgetInstance('auth.password');
        Password::clearResolvedInstance('auth.password');
    }
});
