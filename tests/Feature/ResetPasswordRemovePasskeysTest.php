<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ResetPasswordAction;
use Studeo\Identity\Data\ResetPasswordInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\SignInMethodChangedNotification;
use Studeo\Identity\Support\SignInMethodChange;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function removalUser(string $email, int $passkeys = 0): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create([
        'email' => $email,
        'password' => Hash::make('OldPassword123'),
    ]);

    for ($number = 1; $number <= $passkeys; $number++) {
        $user->passkeys()->create([
            'name' => 'Key '.$number.' of '.$email,
            'credential_id' => 'cred-'.$email.'-'.$number,
            'credential' => ['key' => 'data-'.$number],
        ]);
    }

    return $user;
}

/**
 * @param  array<string, mixed>  $extra
 * @return TestResponse<Response>
 */
function removalReset(TestCase $test, HostUser $user, array $extra = [], ?string $token = null): TestResponse
{
    return $test->postJson('/reset-password', array_merge([
        'token' => $token ?? Password::createToken($user),
        'email' => $user->email,
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ], $extra));
}

function removalPasskeyCount(HostUser $user): int
{
    return DB::table('passkeys')->where('user_id', $user->getKey())->count();
}

function removalStoredPasswordMatches(HostUser $user, string $password): bool
{
    return Hash::check($password, (string) DB::table('users')->where('id', $user->getKey())->value('password'));
}

it('removes every passkey of the user who resets, leaves the passkeys of another user, and sends one notice for each', function (mixed $value) {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 2);
    $other = removalUser('other@example.com', 1);

    removalReset($this, $user, ['remove_passkeys' => $value])->assertOk();

    expect(removalPasskeyCount($user))->toBe(0)
        ->and(removalPasskeyCount($other))->toBe(1)
        ->and(removalStoredPasswordMatches($user, 'NewValidPassword123'))->toBeTrue();
    Notification::assertSentOnDemandTimes(SignInMethodChangedNotification::class, 3);

    foreach (['Key 1 of owner@example.com', 'Key 2 of owner@example.com'] as $name) {
        Notification::assertSentOnDemand(
            SignInMethodChangedNotification::class,
            fn (SignInMethodChangedNotification $notice, array $channels, $notifiable) => $notice->change === SignInMethodChange::PasskeyDeleted
                && $notice->passkeyName === $name
                && $notifiable->routes['mail'] === 'owner@example.com'
        );
    }
})->with([
    'true' => [true],
    'the string 1' => ['1'],
    'the number 1' => [1],
]);

it('leaves the passkeys when the field is false or absent', function (array $extra) {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 2);

    removalReset($this, $user, $extra)->assertOk();

    expect(removalPasskeyCount($user))->toBe(2);
    Notification::assertSentOnDemandTimes(SignInMethodChangedNotification::class, 1);
})->with([
    'absent' => [[]],
    'false' => [['remove_passkeys' => false]],
    'the string 0' => [['remove_passkeys' => '0']],
    'null' => [['remove_passkeys' => null]],
]);

it('answers 422 under remove_passkeys for a value that is not a boolean and removes nothing', function (mixed $value) {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 2);

    removalReset($this, $user, ['remove_passkeys' => $value])
        ->assertStatus(422)
        ->assertJsonValidationErrors('remove_passkeys');

    expect(removalPasskeyCount($user))->toBe(2)
        ->and(removalStoredPasswordMatches($user, 'OldPassword123'))->toBeTrue();
    Notification::assertNothingSent();
})->with([
    'a word' => ['maybe'],
    'the string true' => ['true'],
    'the string on' => ['on'],
    'an array' => [['yes']],
]);

it('removes nothing when the new password is refused', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 2);

    removalReset($this, $user, ['remove_passkeys' => true, 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    expect(removalPasskeyCount($user))->toBe(2);
    Notification::assertNothingSent();
});

it('removes nothing when the token is invalid', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 2);

    removalReset($this, $user, ['remove_passkeys' => true], 'not-a-token')
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    expect(removalPasskeyCount($user))->toBe(2)
        ->and(removalStoredPasswordMatches($user, 'OldPassword123'))->toBeTrue();
    Notification::assertNothingSent();
});

it('removes nothing for a suspended user', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 2);
    $token = Password::createToken($user);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_'.$user->getKey(),
        'suspended_at' => now(),
    ]);

    removalReset($this, $user, ['remove_passkeys' => true], $token)->assertStatus(422);

    expect(removalPasskeyCount($user))->toBe(2);
    Notification::assertNothingSent();
});

it('leaves the second factor untouched', function () {
    /** @var TestCase $this */
    Notification::fake();
    $user = removalUser('owner@example.com', 1);
    $user->forceFill([
        'two_factor_secret' => 'secret-value',
        'two_factor_recovery_codes' => 'codes-value',
        'two_factor_confirmed_at' => now(),
    ])->save();

    removalReset($this, $user, ['remove_passkeys' => true])->assertOk();

    $row = DB::table('users')->where('id', $user->getKey())->first();
    expect(removalPasskeyCount($user))->toBe(0)
        ->and($row?->two_factor_secret)->toBe('secret-value')
        ->and($row?->two_factor_recovery_codes)->toBe('codes-value')
        ->and($row?->two_factor_confirmed_at)->not->toBeNull();
});

it('restricts a holder of the owner role whose only second factor was a passkey at the next request', function () {
    /** @var TestCase $this */
    Notification::fake();
    config()->set('identity.require_second_factor', 'admins');
    $removed = removalUser('removed@example.com', 1);
    $kept = removalUser('kept@example.com', 1);
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    $role->users()->attach([$removed->getKey(), $kept->getKey()]);

    removalReset($this, $removed, ['remove_passkeys' => true])->assertOk();
    removalReset($this, $kept)->assertOk();

    $guard = (string) config('fortify.guard');
    $refused = $this->actingAs($removed->fresh() ?? $removed, $guard)->getJson(ApiPath::of('/identity/sessions'));
    $allowed = $this->actingAs($kept->fresh() ?? $kept, $guard)->getJson(ApiPath::of('/identity/sessions'));

    expect($refused->getStatusCode())->toBe(428)
        ->and($refused->json('code'))->toBe('two_factor_required')
        ->and($allowed->getStatusCode())->not->toBe(428);
});

it('refuses a user model that cannot be authenticated, and the password stays as it was', function () {
    $user = removalUser('owner@example.com', 1);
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

    expect(removalPasskeyCount($user))->toBe(1)
        ->and(removalStoredPasswordMatches($user, 'OldPassword123'))->toBeTrue();
});

it('refuses a suspended user in the action itself and removes nothing', function () {
    $user = removalUser('owner@example.com', 2);
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'suspended_'.$user->getKey(),
        'suspended_at' => now(),
    ]);

    expect(fn () => app(ResetPasswordAction::class)($user, ResetPasswordInput::fromValidated([
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
        'remove_passkeys' => true,
    ])))->toThrow(ValidationException::class);

    expect(removalPasskeyCount($user))->toBe(2)
        ->and(removalStoredPasswordMatches($user, 'OldPassword123'))->toBeTrue();
});
