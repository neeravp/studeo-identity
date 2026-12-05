<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.rate_limits.two_factor', ['attempts' => 100, 'decay_seconds' => 60]);
});

function signInChangeUser(string $email): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => $email,
        'password' => Hash::make('ValidPassword123'),
    ]);

    return $user;
}

function signInChangeWithTwoFactor(HostUser $user): string
{
    $secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey(16);

    DB::table('users')->where('id', $user->getKey())->update([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['aaaaa-bbbbb'])),
        'two_factor_confirmed_at' => now(),
    ]);

    return app(Google2FA::class)->getCurrentOtp($secret);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function signInDueChange(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'moved-'.$user->getKey().'@example.com',
        'old_email' => $user->email,
        'requested_at' => now()->subDays(2),
        'confirmed_at' => now()->subDay(),
        'apply_after' => now()->subHour(),
    ], $attributes));

    return $change;
}

it('applies a due change when the user signs in with the old address and the right password', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    signInDueChange($user);

    $this->postJson('/login', ['login_identifier' => 'old@example.com', 'password' => 'ValidPassword123'])
        ->assertSuccessful();

    expect($user->refresh()->email)->toBe('moved-'.$user->getKey().'@example.com');
    $this->assertAuthenticatedAs($user);
});

it('applies nothing when the password is wrong', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    $change = signInDueChange($user);

    $this->postJson('/login', ['login_identifier' => 'old@example.com', 'password' => 'WrongPassword123'])
        ->assertStatus(422);

    expect($user->refresh()->email)->toBe('old@example.com')
        ->and($change->refresh()->applied_at)->toBeNull();
});

it('applies nothing for a suspended user whose password is right', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => 'suspended_mover', 'suspended_at' => now()]);
    $change = signInDueChange($user);

    $this->postJson('/login', ['login_identifier' => 'old@example.com', 'password' => 'ValidPassword123'])
        ->assertStatus(422);

    expect($user->refresh()->email)->toBe('old@example.com')
        ->and($change->refresh()->applied_at)->toBeNull();
});

it('applies nothing when the change is not yet due', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    signInDueChange($user, ['apply_after' => now()->addHour()]);

    $this->postJson('/login', ['login_identifier' => 'old@example.com', 'password' => 'ValidPassword123'])
        ->assertSuccessful();

    expect($user->refresh()->email)->toBe('old@example.com');
});

it('applies a due change only after the second factor code, not at the password step', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    $code = signInChangeWithTwoFactor($user);
    signInDueChange($user);

    $this->postJson('/login', ['login_identifier' => 'old@example.com', 'password' => 'ValidPassword123'])
        ->assertJson(['two_factor' => true]);

    expect(HostUser::query()->whereKey($user->getKey())->value('email'))->toBe('old@example.com');

    $this->postJson('/two-factor-challenge', ['code' => $code])->assertNoContent();

    expect(HostUser::query()->whereKey($user->getKey())->value('email'))->toBe('moved-'.$user->getKey().'@example.com');
});

it('applies a due change of a user who is logged in by other means such as a passkey', function () {
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    signInDueChange($user);

    event(new Login('web', $user, false));

    expect($user->email)->toBe('moved-'.$user->getKey().'@example.com')
        ->and(HostUser::query()->whereKey($user->getKey())->value('email'))->toBe('moved-'.$user->getKey().'@example.com');
});

it('applies the change of the user who logs in and no other due change', function () {
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    $other = signInChangeUser('other@example.com');
    $otherChange = signInDueChange($other);
    $userChange = signInDueChange($user);

    event(new Login('web', $user, false));

    expect($other->refresh()->email)->toBe('other@example.com')
        ->and($otherChange->refresh()->applied_at)->toBeNull()
        ->and($userChange->refresh()->applied_at)->not->toBeNull();
});

it('lets a user without a pending change log in unchanged', function () {
    $user = signInChangeUser('old@example.com');

    event(new Login('web', $user, false));

    expect($user->refresh()->email)->toBe('old@example.com');
});

it('applies the due change of a user whose history holds an older applied change', function () {
    Notification::fake();
    $user = signInChangeUser('old@example.com');
    $history = signInDueChange($user, ['new_email' => 'first@example.com', 'applied_at' => now()->subDays(10)]);
    $due = signInDueChange($user);

    event(new Login('web', $user, false));

    expect($due->refresh()->applied_at)->not->toBeNull()
        ->and($history->refresh()->new_email)->toBe('first@example.com');
});
