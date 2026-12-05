<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\UpdateAccountDetailsAction;
use Studeo\Identity\Data\UpdateAccountDetailsInput;
use Studeo\Identity\Events\EmailChangeRequested;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Notifications\EmailChangeConfirmNotification;
use Studeo\Identity\Notifications\EmailChangeRequestedNotification;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

it('updates only the name when email is omitted', function () {
    $user = HostUser::factory()->create([
        'name' => 'Original Name',
        'email' => 'original@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'name' => 'Updated Name',
    ]));

    $user->refresh();

    expect($user->name)->toBe('Updated Name')
        ->and($user->email)->toBe('original@example.com')
        ->and($user->email_verified_at)->not->toBeNull();

    Notification::assertNothingSent();
});

it('keeps the email verified when only the name changes', function () {
    $user = HostUser::factory()->create([
        'name' => 'Old Name',
        'email' => 'keep@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'name' => 'New Name',
    ]));

    $user->refresh();

    expect($user->email_verified_at)->not->toBeNull();

    Notification::assertNothingSent();
});

it('treats an email that differs from the stored one only in case as unchanged', function () {
    $user = HostUser::factory()->create([
        'email' => 'user@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'USER@EXAMPLE.COM',
    ]));

    $user->refresh();

    expect($user->email)->toBe('user@example.com')
        ->and($user->email_verified_at)->not->toBeNull();

    expect(PendingEmailChange::query()->count())->toBe(0);

    Notification::assertNothingSent();
});

it('rejects duplicate email on account details update', function () {
    HostUser::factory()->create([
        'email' => 'taken@example.com',
    ]);
    $user = HostUser::factory()->create([
        'email' => 'mine@example.com',
    ]);

    $action = app(UpdateAccountDetailsAction::class);

    $errors = null;
    try {
        $action($user, $user, UpdateAccountDetailsInput::fromValidated([
            'email' => 'taken@example.com',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('email');
    expect(PendingEmailChange::query()->count())->toBe(0);
});

it('refuses to update the account details of a user other than the actor', function () {
    $actor = HostUser::factory()->create();
    $target = HostUser::factory()->create();

    $action = app(UpdateAccountDetailsAction::class);

    expect(fn () => $action($actor, $target, UpdateAccountDetailsInput::fromValidated([
        'name' => 'New Name',
    ])))->toThrow(AuthorizationException::class);
});

it('refuses the profile information route without recent confirmation', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $response = $this->actingAs($user)
        ->putJson('/user/profile-information', [
            'name' => 'New Name',
            'email' => 'new@example.com',
        ]);

    $response->assertStatus(423);
});

it('creates a pending change and leaves the address, the verification and the remember token of the account alone', function () {
    /** @var TestCase $this */
    $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));

    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
        'remember_token' => 'remember_token_value',
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'new@example.com',
    ]));

    $user->refresh();

    expect($user->email)->toBe('old@example.com')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->getAttribute('remember_token'))->toBe('remember_token_value');

    $changes = PendingEmailChange::query()->forUser($user)->get();
    expect($changes)->toHaveCount(1);

    /** @var PendingEmailChange $change */
    $change = $changes->first();
    expect($change->new_email)->toBe('new@example.com')
        ->and($change->old_email)->toBe('old@example.com')
        ->and($change->requested_at->format('Y-m-d H:i:s'))->toBe('2026-11-06 10:00:00')
        ->and($change->confirmed_at)->toBeNull()
        ->and($change->apply_after)->toBeNull()
        ->and($change->applied_at)->toBeNull();
});

it('stores the new address trimmed and in lower case in the pending change', function () {
    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => '  New.User@Example.COM  ',
    ]));

    $change = PendingEmailChange::query()->forUser($user)->first();
    assert($change instanceof PendingEmailChange);
    expect($change->new_email)->toBe('new.user@example.com');
});

it('sends the confirm link to the new address only, queued', function () {
    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'new@example.com',
    ]));

    Notification::assertSentOnDemand(
        EmailChangeConfirmNotification::class,
        function ($notification, array $channels, $notifiable) {
            return $notification instanceof ShouldQueue
                && $notification instanceof EmailChangeConfirmNotification
                && $notifiable->routes['mail'] === 'new@example.com';
        }
    );

    Notification::assertNotSentTo($user, VerifyEmail::class);
});

it('sends the notice with the cancel link to the old address, queued', function () {
    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'new@example.com',
    ]));

    Notification::assertSentOnDemand(
        EmailChangeRequestedNotification::class,
        function ($notification, array $channels, $notifiable) {
            return $notification instanceof ShouldQueue
                && $notification instanceof EmailChangeRequestedNotification
                && $notifiable->routes['mail'] === 'old@example.com'
                && $notification->newEmail === 'new@example.com';
        }
    );
});

it('puts the confirm link and the cancel link of this change into the mails', function () {
    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'new@example.com',
    ]));

    $change = PendingEmailChange::query()->forUser($user)->first();
    assert($change instanceof PendingEmailChange);

    Notification::assertSentOnDemand(
        EmailChangeConfirmNotification::class,
        function (EmailChangeConfirmNotification $notification, array $channels, $notifiable) use ($change) {
            return str_contains($notification->confirmUrl, '/identity/email-change/'.$change->id.'/confirm');
        }
    );

    Notification::assertSentOnDemand(
        EmailChangeRequestedNotification::class,
        function (EmailChangeRequestedNotification $notification, array $channels, $notifiable) use ($change) {
            return str_contains($notification->cancelUrl, '/identity/email-change/'.$change->id.'/cancel');
        }
    );
});

it('replaces the pending change of the user when a second change is requested and keeps the history', function () {
    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    $applied = PendingEmailChange::query()->create([
        'user_id' => $user->getKey(),
        'new_email' => 'historical@example.com',
        'old_email' => 'ancient@example.com',
        'requested_at' => now()->subDays(5),
        'applied_at' => now()->subDays(4),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'first@example.com',
    ]));

    $firstPending = PendingEmailChange::query()->pending()->forUser($user)->first();
    assert($firstPending instanceof PendingEmailChange);

    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'second@example.com',
    ]));

    $allRows = PendingEmailChange::query()->forUser($user)->orderBy('id')->get();
    expect($allRows)->toHaveCount(2);

    $survivingApplied = $allRows->first();
    $survivingPending = $allRows->last();
    assert($survivingApplied instanceof PendingEmailChange);
    assert($survivingPending instanceof PendingEmailChange);

    expect($survivingApplied->id)->toBe($applied->id)
        ->and($survivingApplied->id)->toBeLessThan($survivingPending->id)
        ->and($survivingPending->id)->not->toBe($firstPending->id)
        ->and($survivingPending->new_email)->toBe('second@example.com')
        ->and($survivingPending->applied_at)->toBeNull();
});

it('writes the name at once and leaves the email pending when both are sent', function () {
    $user = HostUser::factory()->create([
        'name' => 'Old Name',
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'name' => 'New Name',
        'email' => 'new@example.com',
    ]));

    $user->refresh();

    expect($user->name)->toBe('New Name')
        ->and($user->email)->toBe('old@example.com');

    expect(PendingEmailChange::query()->forUser($user)->count())->toBe(1);
});

it('dispatches EmailChangeRequested with the user key and both addresses', function () {
    Event::fake([EmailChangeRequested::class]);

    $user = HostUser::factory()->create([
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'email' => 'new@example.com',
    ]));

    Event::assertDispatched(
        EmailChangeRequested::class,
        fn (EmailChangeRequested $e): bool => $e->userId === $user->getKey()
            && $e->oldEmail === 'old@example.com'
            && $e->newEmail === 'new@example.com'
    );
});

it('creates no pending change and sends nothing when only the name changes', function () {
    $user = HostUser::factory()->create([
        'name' => 'Old Name',
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    Notification::fake();

    $action = app(UpdateAccountDetailsAction::class);
    $action($user, $user, UpdateAccountDetailsInput::fromValidated([
        'name' => 'New Name',
    ]));

    expect(PendingEmailChange::query()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('answers the profile information route and leaves the address pending', function () {
    /** @var TestCase $this */
    Notification::fake();

    $user = HostUser::factory()->create([
        'name' => 'Old Name',
        'email' => 'old@example.com',
        'email_verified_at' => now(),
    ]);

    $timestamp = (int) now()->timestamp;

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->putJson('/user/profile-information', [
            'name' => 'New Name',
            'email' => 'new@example.com',
        ]);

    $response->assertOk();

    $user->refresh();

    expect($user->name)->toBe('New Name')
        ->and($user->email)->toBe('old@example.com')
        ->and($user->email_verified_at)->not->toBeNull();

    expect(PendingEmailChange::query()->forUser($user)->count())->toBe(1);

    Notification::assertSentOnDemand(EmailChangeConfirmNotification::class);
    Notification::assertSentOnDemand(EmailChangeRequestedNotification::class);
});
