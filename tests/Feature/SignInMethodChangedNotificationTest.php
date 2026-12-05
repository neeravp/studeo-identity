<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Studeo\Identity\Listeners\AcceptInvitationOnPasswordReset;
use Studeo\Identity\Listeners\SendSignInMethodChangedNotification;
use Studeo\Identity\Notifications\SignInMethodChangedNotification;
use Studeo\Identity\Support\SignInMethodChange;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 12:00:00');
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function signInNoticeUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => 'owner@example.com',
        'password' => Hash::make('OldPassword123'),
    ]);

    return $user;
}

/**
 * The Fortify events type their user as a class of the application; the class name keeps the
 * fixture user out of that constructor type.
 *
 * @param  class-string  $class
 */
function signInNoticeEvent(string $class, HostUser $user): object
{
    return new $class($user);
}

function signInNoticePasskey(string $name): Passkey
{
    $passkey = new Passkey;
    $passkey->forceFill(['name' => $name]);

    return $passkey;
}

function assertSignInNotice(SignInMethodChange $change, ?string $passkeyName = null): void
{
    Notification::assertSentOnDemandTimes(SignInMethodChangedNotification::class, 1);
    Notification::assertSentOnDemand(
        SignInMethodChangedNotification::class,
        fn (SignInMethodChangedNotification $notice, array $channels, $notifiable) => $notifiable->routes['mail'] === 'owner@example.com'
            && $notice->change === $change
            && $notice->passkeyName === $passkeyName
            && in_array(ShouldQueue::class, class_implements($notice), true)
            && $channels === ['mail']
    );
}

it('sends one notice to the email address when a passkey is registered and names the passkey', function () {
    Notification::fake();

    event(new PasskeyRegistered(signInNoticeUser(), signInNoticePasskey('Work laptop')));

    assertSignInNotice(SignInMethodChange::PasskeyRegistered, 'Work laptop');
});

it('sends one notice when a passkey is deleted and names the passkey', function () {
    Notification::fake();

    event(new PasskeyDeleted(signInNoticeUser(), signInNoticePasskey('Old phone')));

    assertSignInNotice(SignInMethodChange::PasskeyDeleted, 'Old phone');
});

it('sends one notice when the second factor is confirmed', function () {
    Notification::fake();

    event(signInNoticeEvent(TwoFactorAuthenticationConfirmed::class, signInNoticeUser()));

    assertSignInNotice(SignInMethodChange::SecondFactorEnabled);
});

it('sends one notice when the recovery codes are generated', function () {
    Notification::fake();

    event(signInNoticeEvent(RecoveryCodesGenerated::class, signInNoticeUser()));

    assertSignInNotice(SignInMethodChange::RecoveryCodesRegenerated);
});

it('sends one notice when a password is changed through the authenticated route', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInNoticeUser();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->putJson('/user/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ])->assertOk();

    assertSignInNotice(SignInMethodChange::PasswordChanged);
});

it('sends one notice when a password is reset through the reset route', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInNoticeUser();
    $token = Password::createToken($user);

    $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'owner@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ])->assertOk();

    assertSignInNotice(SignInMethodChange::PasswordChanged);
});

it('sends no notice when a password is refused', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = signInNoticeUser();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->putJson('/user/password', [
            'current_password' => 'WrongPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ])->assertStatus(422);

    Notification::assertNothingSent();
});

it('sends a notice when the second factor is turned off while it was active', function () {
    Notification::fake();
    $user = signInNoticeUser();
    $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();
    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

    event(signInNoticeEvent(TwoFactorAuthenticationDisabled::class, $user));

    assertSignInNotice(SignInMethodChange::SecondFactorDisabled);
});

it('sends no notice when an abandoned set-up of the second factor is turned off', function () {
    Notification::fake();
    $user = signInNoticeUser();
    $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => null])->save();
    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null])->save();

    event(signInNoticeEvent(TwoFactorAuthenticationDisabled::class, $user));

    Notification::assertNothingSent();
});

it('sends no notice when a second factor is created but not confirmed or a recovery code is used', function (Closure $makeEvent) {
    Notification::fake();

    event($makeEvent(signInNoticeUser()));

    Notification::assertNothingSent();
})->with([
    'a created secret' => [fn (HostUser $user) => signInNoticeEvent(TwoFactorAuthenticationEnabled::class, $user)],
    'a used recovery code' => [fn (HostUser $user) => new RecoveryCodeReplaced($user, 'used-code')],
]);

it('sends nothing when the user has no email address', function () {
    Notification::fake();
    $user = signInNoticeUser();
    $user->setAttribute('email', '');

    event(signInNoticeEvent(TwoFactorAuthenticationConfirmed::class, $user));

    Notification::assertNothingSent();
});

it('says what changed and when, tells the user to reset the password, and carries no secret', function (SignInMethodChange $change, ?string $name, string $sentence) {
    $notice = new SignInMethodChangedNotification($change, now()->toImmutable(), $name);
    $mail = $notice->toMail(new HostUser);
    $content = implode(' ', array_merge([(string) $mail->subject], array_map(fn ($line) => (string) $line, $mail->introLines)));

    expect($content)->toContain($sentence)
        ->and($content)->toContain('2026-11-07 12:00:00')
        ->and($content)->toContain('reset your password immediately, choose to remove your passkeys, and contact support')
        ->and($content)->not->toContain('secret');
})->with([
    'passkey added' => [SignInMethodChange::PasskeyRegistered, 'Work laptop', 'A passkey named Work laptop was added'],
    'passkey removed' => [SignInMethodChange::PasskeyDeleted, 'Old phone', 'The passkey named Old phone was removed'],
    'second factor on' => [SignInMethodChange::SecondFactorEnabled, null, 'Two-factor authentication was turned on'],
    'second factor off' => [SignInMethodChange::SecondFactorDisabled, null, 'Two-factor authentication was turned off'],
    'recovery codes' => [SignInMethodChange::RecoveryCodesRegenerated, null, 'recovery codes of your account were replaced'],
    'password' => [SignInMethodChange::PasswordChanged, null, 'The password of your account was changed'],
]);

function invitedUserAwaitingFirstPassword(): HostUser
{
    $user = signInNoticeUser();
    app(UserProfileAllocator::class)->allocate($user, now()->subDay());

    return $user;
}

it('sends no password notice when an invitation is accepted by the first password, in either listener order', function (bool $acceptFirst) {
    Notification::fake();
    $user = invitedUserAwaitingFirstPassword();
    $user->forceFill(['password' => Hash::make('NewValidPassword123')])->save();
    $event = new PasswordReset($user);

    $listeners = [
        fn () => (new AcceptInvitationOnPasswordReset)->handle($event),
        fn () => (new SendSignInMethodChangedNotification)->passwordReset($event),
    ];

    foreach ($acceptFirst ? $listeners : array_reverse($listeners) as $listener) {
        $listener();
    }

    Notification::assertNothingSent();
    expect(DB::table('identity_user_profiles')->where('user_id', $user->getKey())->value('invitation_accepted_at'))->not->toBeNull();
})->with([
    'acceptance runs first' => true,
    'acceptance runs second' => false,
]);

it('sends the password notice when a user who accepted the invitation earlier resets the password', function () {
    Notification::fake();
    $user = invitedUserAwaitingFirstPassword();
    DB::table('identity_user_profiles')->where('user_id', $user->getKey())->update([
        'invitation_accepted_at' => now()->subDays(3),
    ]);
    $user->forceFill(['password' => Hash::make('NewValidPassword123')])->save();

    event(new PasswordReset($user));

    assertSignInNotice(SignInMethodChange::PasswordChanged);
});

it('sends the password notice for a user without an invitation', function () {
    Notification::fake();
    $user = signInNoticeUser();
    app(UserProfileAllocator::class)->ensureFor($user);

    event(new PasswordReset($user));

    assertSignInNotice(SignInMethodChange::PasswordChanged);
});

it('sends no password notice on the reset route that accepts an invitation', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = invitedUserAwaitingFirstPassword();
    $token = Password::createToken($user);

    $this->postJson('/reset-password', [
        'token' => $token,
        'email' => 'owner@example.com',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ])->assertOk();

    Notification::assertNothingSent();
});

it('sends the password notice for the authenticated change of a user whose invitation is still open', function () {
    Notification::fake();
    $user = invitedUserAwaitingFirstPassword();

    event(signInNoticeEvent(PasswordUpdatedViaController::class, $user));

    assertSignInNotice(SignInMethodChange::PasswordChanged);
});
