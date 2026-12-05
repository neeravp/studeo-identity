<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ResetPasswordAction;
use Studeo\Identity\Data\ResetPasswordInput;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function pwDiscardUser(string $email): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => $email,
        'password' => Hash::make('OldPassword123'),
    ]);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function pwDiscardChange(HostUser $user, string $newEmail, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => $newEmail,
        'old_email' => $user->email,
        'requested_at' => now()->subHour(),
    ], $attributes));

    return $change;
}

function pwDiscardConfirmedChange(HostUser $user, string $newEmail): PendingEmailChange
{
    return pwDiscardChange($user, $newEmail, [
        'confirmed_at' => now()->subMinutes(30),
        'apply_after' => now()->addHours(23),
    ]);
}

/**
 * @param  array<string, mixed>  $extra
 * @return TestResponse<Response>
 */
function pwDiscardReset(TestCase $test, HostUser $user, array $extra = []): TestResponse
{
    return $test->postJson('/reset-password', array_merge([
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ], $extra));
}

/**
 * @param  array<string, mixed>  $extra
 * @return TestResponse<Response>
 */
function pwDiscardChangeRoute(TestCase $test, HostUser $user, array $extra = []): TestResponse
{
    return $test->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => (int) now()->timestamp])
        ->putJson('/user/password', array_merge([
            'current_password' => 'OldPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ], $extra));
}

function pwDiscardOpenCount(HostUser $user): int
{
    return PendingEmailChange::query()->pending()->forUser($user)->count();
}

function pwDiscardPasswordMatches(HostUser $user, string $password): bool
{
    return Hash::check($password, (string) DB::table('users')->where('id', $user->getKey())->value('password'));
}

it('discards the open email change of the user who resets the password, confirmed or not', function (bool $confirmed) {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');
    $confirmed ? pwDiscardConfirmedChange($user, 'attacker@example.net') : pwDiscardChange($user, 'attacker@example.net');

    pwDiscardReset($this, $user)->assertOk();

    expect(pwDiscardOpenCount($user))->toBe(0)
        ->and(pwDiscardPasswordMatches($user, 'NewValidPassword123'))->toBeTrue()
        ->and(DB::table('users')->where('id', $user->getKey())->value('email'))->toBe('owner@example.com');
    Event::assertDispatchedTimes(EmailChangeCancelled::class, 1);
    Event::assertDispatched(
        EmailChangeCancelled::class,
        fn (EmailChangeCancelled $event) => $event->userId === $user->getKey() && $event->newEmail === 'attacker@example.net'
    );
})->with([
    'confirmed' => [true],
    'not confirmed' => [false],
]);

it('keeps the applied history and the open change of another user when a password is reset', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = pwDiscardUser('owner@example.com');
    $other = pwDiscardUser('other@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');
    pwDiscardConfirmedChange($other, 'other-new@example.net');
    pwDiscardChange($user, 'history@example.net', ['applied_at' => now()->subDay()]);

    pwDiscardReset($this, $user)->assertOk();

    expect(pwDiscardOpenCount($user))->toBe(0)
        ->and(pwDiscardOpenCount($other))->toBe(1)
        ->and(PendingEmailChange::query()->applied()->forUser($user)->count())->toBe(1);
});

it('dispatches no cancellation when a password is reset and no email change is open', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');

    pwDiscardReset($this, $user)->assertOk();

    Event::assertNotDispatched(EmailChangeCancelled::class);
});

it('keeps the open email change when the new password of a reset is refused', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');

    pwDiscardReset($this, $user, ['password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();

    expect(pwDiscardOpenCount($user))->toBe(1)
        ->and(pwDiscardPasswordMatches($user, 'OldPassword123'))->toBeTrue();
    Event::assertNotDispatched(EmailChangeCancelled::class);
});

it('keeps the open email change when the reset fails inside its transaction', function () {
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');
    $plain = new class extends Model
    {
        protected $table = 'users';
    };
    $plain->forceFill(['id' => $user->getKey()]);
    $plain->exists = true;

    expect(fn () => app(ResetPasswordAction::class)($plain, ResetPasswordInput::fromValidated([
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
        'remove_passkeys' => true,
    ])))->toThrow(LogicException::class);

    expect(pwDiscardOpenCount($user))->toBe(1)
        ->and(pwDiscardPasswordMatches($user, 'OldPassword123'))->toBeTrue();
    Event::assertNotDispatched(EmailChangeCancelled::class);
});

it('refuses a suspended user in the reset action and keeps the open email change', function () {
    $user = pwDiscardUser('owner@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_'.$user->getKey(),
        'suspended_at' => now(),
    ]);

    expect(fn () => app(ResetPasswordAction::class)($user, ResetPasswordInput::fromValidated([
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ])))->toThrow(ValidationException::class);

    expect(pwDiscardOpenCount($user))->toBe(1);
});

it('discards the open email change of the user who changes the password, confirmed or not', function (bool $confirmed) {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');
    $confirmed ? pwDiscardConfirmedChange($user, 'attacker@example.net') : pwDiscardChange($user, 'attacker@example.net');

    pwDiscardChangeRoute($this, $user)->assertOk();

    expect(pwDiscardOpenCount($user))->toBe(0)
        ->and(pwDiscardPasswordMatches($user, 'NewValidPassword123'))->toBeTrue()
        ->and(DB::table('users')->where('id', $user->getKey())->value('email'))->toBe('owner@example.com');
    Event::assertDispatchedTimes(EmailChangeCancelled::class, 1);
    Event::assertDispatched(
        EmailChangeCancelled::class,
        fn (EmailChangeCancelled $event) => $event->userId === $user->getKey() && $event->newEmail === 'attacker@example.net'
    );
})->with([
    'confirmed' => [true],
    'not confirmed' => [false],
]);

it('keeps the applied history and the open change of another user when a password is changed', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = pwDiscardUser('owner@example.com');
    $other = pwDiscardUser('other@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');
    pwDiscardConfirmedChange($other, 'other-new@example.net');
    pwDiscardChange($user, 'history@example.net', ['applied_at' => now()->subDay()]);

    pwDiscardChangeRoute($this, $user)->assertOk();

    expect(pwDiscardOpenCount($user))->toBe(0)
        ->and(pwDiscardOpenCount($other))->toBe(1)
        ->and(PendingEmailChange::query()->applied()->forUser($user)->count())->toBe(1);
});

it('dispatches no cancellation when a password is changed and no email change is open', function () {
    /** @var TestCase $this */
    Notification::fake();
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');

    pwDiscardChangeRoute($this, $user)->assertOk();

    Event::assertNotDispatched(EmailChangeCancelled::class);
});

it('keeps the open email change when the current password of a change is wrong', function () {
    /** @var TestCase $this */
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');

    pwDiscardChangeRoute($this, $user, ['current_password' => 'WrongPassword123'])->assertUnprocessable();

    expect(pwDiscardOpenCount($user))->toBe(1)
        ->and(pwDiscardPasswordMatches($user, 'OldPassword123'))->toBeTrue();
    Event::assertNotDispatched(EmailChangeCancelled::class);
});

it('keeps the open email change when the new password of a change is refused', function () {
    /** @var TestCase $this */
    Event::fake([EmailChangeCancelled::class]);
    $user = pwDiscardUser('owner@example.com');
    pwDiscardConfirmedChange($user, 'attacker@example.net');

    pwDiscardChangeRoute($this, $user, ['password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();

    expect(pwDiscardOpenCount($user))->toBe(1)
        ->and(pwDiscardPasswordMatches($user, 'OldPassword123'))->toBeTrue();
    Event::assertNotDispatched(EmailChangeCancelled::class);
});

it('names the address of the newest open change and nothing when none is open', function () {
    $user = pwDiscardUser('owner@example.com');

    expect(PendingEmailChange::discardOpenFor($user))->toBeNull();

    pwDiscardChange($user, 'older@example.net');
    pwDiscardChange($user, 'newer@example.net');

    expect(PendingEmailChange::discardOpenFor($user))->toBe('newer@example.net')
        ->and(pwDiscardOpenCount($user))->toBe(0);
});
