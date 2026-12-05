<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Studeo\Identity\Actions\ShowProfileAction;
use Studeo\Identity\Data\UserData;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function showProfileUser(array $attributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create($attributes);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function showProfileWithProfile(HostUser $user, array $attributes = []): UserProfile
{
    return UserProfile::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'username' => 'prof_'.$user->getKey().'_'.uniqid(),
    ], $attributes));
}

it('builds the account state of the user from the user and the profile', function () {
    $user = showProfileUser([
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
    ]);
    showProfileWithProfile($user, [
        'username' => 'janedoe',
        'bio' => 'My bio text',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/avatar.png',
        'timezone' => 'UTC',
    ]);

    $result = app(ShowProfileAction::class)($user, $user);

    expect($result)->toBeInstanceOf(UserData::class)
        ->and($result->id)->toBe((string) $user->getKey())
        ->and($result->name)->toBe('Jane Doe')
        ->and($result->username)->toBe('janedoe')
        ->and($result->email)->toBe('jane@example.com')
        ->and($result->bio)->toBe('My bio text')
        ->and($result->phone)->toBe('+1234567890')
        ->and($result->avatar)->toBe('https://example.com/avatar.png')
        ->and($result->timezone)->toBe('UTC');
});

it('tells whether the email address is verified', function (?string $verifiedAt, bool $expected) {
    $user = showProfileUser([
        'email_verified_at' => $verifiedAt !== null ? now() : null,
    ]);
    showProfileWithProfile($user);

    $result = app(ShowProfileAction::class)($user, $user);

    expect($result->emailVerified)->toBe($expected);
})->with([
    'unverified' => [null, false],
    'verified' => ['verified', true],
]);

it('reports two-factor only when the secret and the confirmation are both set', function (?string $secret, bool $confirmed, bool $expected) {
    $user = showProfileUser([
        'two_factor_secret' => $secret,
        'two_factor_confirmed_at' => $confirmed ? now() : null,
    ]);
    showProfileWithProfile($user);

    $result = app(ShowProfileAction::class)($user, $user);

    expect($result->twoFactorEnabled)->toBe($expected);
})->with([
    'neither' => [null, false, false],
    'secret only' => ['secret-123', false, false],
    'both' => ['secret-123', true, true],
]);

it('reports passkeys only for the passkeys of this user', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);

    $other = showProfileUser();
    showProfileWithProfile($other);

    $action = app(ShowProfileAction::class);

    expect($action($user, $user)->hasPasskeys)->toBeFalse();

    DB::table('passkeys')->insert([
        'user_id' => $other->getKey(),
        'name' => 'Other Passkey',
        'credential_id' => 'cred-other-'.uniqid(),
        'credential' => json_encode(['dummy' => 'value']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($action($user, $user)->hasPasskeys)->toBeFalse();

    DB::table('passkeys')->insert([
        'user_id' => $user->getKey(),
        'name' => 'User Passkey',
        'credential_id' => 'cred-user-'.uniqid(),
        'credential' => json_encode(['dummy' => 'value']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($action($user, $user)->hasPasskeys)->toBeTrue();
});

it('lists the role slugs of the user in alphabetical order', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);

    $editor = Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);
    $author = Role::firstOrCreate(['slug' => 'author'], ['name' => 'Author']);
    Role::firstOrCreate(['slug' => 'moderator'], ['name' => 'Moderator']);

    $editor->users()->attach($user->getKey());
    $author->users()->attach($user->getKey());

    $result = app(ShowProfileAction::class)($user, $user);

    expect($result->roles)->toBe(['author', 'editor']);
});

it('refuses another user as the target', function () {
    $actor = showProfileUser();
    showProfileWithProfile($actor);

    $target = showProfileUser();
    showProfileWithProfile($target);

    $caught = null;

    try {
        app(ShowProfileAction::class)($actor, $target);
    } catch (AuthorizationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AuthorizationException::class);
});

it('never carries a secret or a hash', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);

    $result = app(ShowProfileAction::class)($user, $user);
    $data = (array) $result;

    expect(array_keys($data))->toHaveCount(14)
        ->and($data)->not->toHaveKey('password')
        ->and($data)->not->toHaveKey('remember_token')
        ->and($data)->not->toHaveKey('two_factor_secret');
});

it('reports no pending email when the user has no open change', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);

    PendingEmailChange::create([
        'user_id' => $user->getKey(),
        'new_email' => 'done@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now()->subDay(),
        'applied_at' => now(),
    ]);

    expect(app(ShowProfileAction::class)($user, $user)->pendingEmail)->toBeNull();
});

it('reports an unconfirmed pending email without an apply time', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);

    PendingEmailChange::create([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now(),
    ]);

    $pending = app(ShowProfileAction::class)($user, $user)->pendingEmail;

    expect($pending)->not->toBeNull()
        ->and($pending?->address)->toBe('new@example.test')
        ->and($pending?->confirmed)->toBeFalse()
        ->and($pending?->appliesAt)->toBeNull();
});

it('reports a confirmed pending email with its apply time', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);
    $applyAfter = now()->addHours(24)->startOfSecond();

    PendingEmailChange::create([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now(),
        'confirmed_at' => now(),
        'apply_after' => $applyAfter,
    ]);

    $pending = app(ShowProfileAction::class)($user, $user)->pendingEmail;

    expect($pending?->confirmed)->toBeTrue()
        ->and($pending?->appliesAt)->toBe($applyAfter->toIso8601String());
});

it('reports the pending email of the user and of nobody else', function () {
    $user = showProfileUser();
    showProfileWithProfile($user);
    $other = showProfileUser();

    PendingEmailChange::create([
        'user_id' => $other->getKey(),
        'new_email' => 'other@example.test',
        'old_email' => 'o@example.test',
        'requested_at' => now(),
    ]);

    expect(app(ShowProfileAction::class)($user, $user)->pendingEmail)->toBeNull();
});
