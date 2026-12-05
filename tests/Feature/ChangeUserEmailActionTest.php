<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ChangeUserEmailAction;
use Studeo\Identity\Events\UserEmailChangedByAdministrator;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Notifications\EmailChangedByAdministratorNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function changeEmailAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function changeEmailTarget(string $email = 'old@example.com'): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => $email, 'email_verified_at' => now()]);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function changeEmailRow(HostUser $user, array $attributes = []): PendingEmailChange
{
    /** @var PendingEmailChange $change */
    $change = PendingEmailChange::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'new_email' => 'row-'.uniqid().'@example.com',
        'old_email' => $user->email,
        'requested_at' => now()->subDay(),
    ], $attributes));

    return $change;
}

it('changes the address to the trimmed lower-case form and clears the verification', function () {
    Notification::fake();
    $admin = changeEmailAdmin();
    $target = changeEmailTarget();

    app(ChangeUserEmailAction::class)($admin, $target, '  New.Address@Example.COM ');

    expect(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe('new.address@example.com')
        ->and(DB::table('users')->where('id', $target->getKey())->value('email_verified_at'))->toBeNull();
});

it('replaces the open change of the target by an applied history row and leaves other users alone', function () {
    Notification::fake();
    $admin = changeEmailAdmin();
    $target = changeEmailTarget();
    $other = changeEmailTarget('other@example.com');
    $earlier = changeEmailRow($target, ['applied_at' => now()->subDays(5)]);
    changeEmailRow($target);
    $otherOpen = changeEmailRow($other);

    app(ChangeUserEmailAction::class)($admin, $target, 'new@example.com');

    $rows = PendingEmailChange::query()->forUser($target)->orderBy('id')->get();
    $latest = $rows->last();

    expect($rows)->toHaveCount(2)
        ->and($rows->first()?->id)->toBe($earlier->id)
        ->and(PendingEmailChange::query()->pending()->forUser($target)->count())->toBe(0)
        ->and($latest?->old_email)->toBe('old@example.com')
        ->and($latest?->new_email)->toBe('new@example.com')
        ->and($latest?->applied_at)->not->toBeNull()
        ->and(PendingEmailChange::query()->whereKey($otherOpen->id)->exists())->toBeTrue();
});

it('sends the verification to the new address, a notice to both addresses and the event with the actor', function () {
    Notification::fake();
    Event::fake([UserEmailChangedByAdministrator::class]);
    $admin = changeEmailAdmin();
    $target = changeEmailTarget();

    app(ChangeUserEmailAction::class)($admin, $target, 'new@example.com');

    Notification::assertSentTo($target, VerifyEmail::class, fn ($notification, array $channels, $notifiable) => $notifiable->email === 'new@example.com');

    foreach (['old@example.com', 'new@example.com'] as $address) {
        Notification::assertSentOnDemand(
            EmailChangedByAdministratorNotification::class,
            fn (EmailChangedByAdministratorNotification $notification, array $channels, $notifiable) => $notifiable->routes['mail'] === $address
                && $notification->oldEmail === 'old@example.com'
                && $notification->newEmail === 'new@example.com',
        );
    }

    Event::assertDispatched(
        UserEmailChangedByAdministrator::class,
        fn (UserEmailChangedByAdministrator $event) => $event->userId === $target->getKey()
            && $event->actorId === $admin->getKey()
            && $event->oldEmail === 'old@example.com'
            && $event->newEmail === 'new@example.com',
    );
});

it('ends every session of the target, clears the remember token and deletes the reset token', function () {
    /** @var TestCase $this */
    Notification::fake();
    Route::get('/reset-password/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();

    config()->set('session.driver', 'database');

    $admin = changeEmailAdmin();
    $target = changeEmailTarget();
    $other = changeEmailTarget('other@example.com');
    $target->setRememberToken('target-token');
    $target->save();
    $other->setRememberToken('other-token');
    $other->save();
    Password::createToken($target);
    Password::createToken($other);

    foreach ([$target, $other] as $user) {
        DB::table('sessions')->insert([
            'id' => 'session-'.$user->getKey(),
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'ChangeUserEmailActionTest',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);
    }

    app(ChangeUserEmailAction::class)($admin, $target, 'new@example.com');

    expect(DB::table('sessions')->where('user_id', $target->getKey())->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $other->getKey())->exists())->toBeTrue()
        ->and(DB::table('users')->where('id', $target->getKey())->value('remember_token'))->toBeNull()
        ->and(DB::table('users')->where('id', $other->getKey())->value('remember_token'))->toBe('other-token')
        ->and(DB::table('password_reset_tokens')->where('email', 'old@example.com')->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', 'other@example.com')->exists())->toBeTrue();
});

it('changes the address of a suspended target', function () {
    Notification::fake();
    $admin = changeEmailAdmin();
    $target = changeEmailTarget();
    UserProfile::query()->create(['user_id' => $target->getKey(), 'username' => 'suspended_target', 'suspended_at' => now()]);

    app(ChangeUserEmailAction::class)($admin, $target, 'new@example.com');

    expect(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe('new@example.com');
});

it('refuses an actor who is not the administrator, the administrator themselves and an administrator target', function (string $case) {
    Notification::fake();
    $admin = changeEmailAdmin();
    $target = changeEmailTarget();

    $actor = match ($case) {
        'ordinary user' => changeEmailTarget('ordinary@example.com'),
        default => $admin,
    };

    if ($case === 'oneself') {
        $target = $admin;
    }

    if ($case === 'administrator target') {
        $target = changeEmailAdmin();
    }

    $before = (string) DB::table('users')->where('id', $target->getKey())->value('email');
    $caught = null;

    try {
        app(ChangeUserEmailAction::class)($actor, $target, 'new@example.com');
    } catch (AuthorizationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AuthorizationException::class)
        ->and(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe($before);
    Notification::assertNothingSent();
})->with([
    'ordinary user' => ['ordinary user'],
    'oneself' => ['oneself'],
    'administrator target' => ['administrator target'],
]);

it('refuses an address that is taken, unchanged or malformed under the email key and changes nothing', function (string $address) {
    Notification::fake();
    $admin = changeEmailAdmin();
    $target = changeEmailTarget();
    changeEmailTarget('taken@example.com');
    $open = changeEmailRow($target);
    $caught = null;

    try {
        app(ChangeUserEmailAction::class)($admin, $target, $address);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class)
        ->and($caught?->errors())->toHaveKey('email')
        ->and(DB::table('users')->where('id', $target->getKey())->value('email'))->toBe('old@example.com')
        ->and(PendingEmailChange::query()->pending()->whereKey($open->id)->exists())->toBeTrue();
    Notification::assertNothingSent();
})->with([
    'taken' => ['taken@example.com'],
    'taken in other case' => [' Taken@Example.com'],
    'unchanged' => ['old@example.com'],
    'malformed' => ['not-an-email'],
]);
