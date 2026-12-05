<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

it('verifies the email address through the signed verification link', function () {
    /** @var TestCase $this */
    Event::fake([Verified::class]);

    $user = HostUser::factory()->create([
        'email_verified_at' => null,
    ]);

    $url = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        [
            'id' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ]
    );

    $response = $this->actingAs($user)->getJson($url);

    $response->assertNoContent();
    $user->refresh();
    expect($user->hasVerifiedEmail())->toBeTrue();
    Event::assertDispatched(Verified::class);
});

it('refuses a verification link with an invalid signature', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email_verified_at' => null,
    ]);

    $url = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        [
            'id' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ]
    );

    $tamperedUrl = $url.'tampered';

    $response = $this->actingAs($user)->getJson($tamperedUrl);

    $response->assertForbidden();
    $user->refresh();
    expect($user->hasVerifiedEmail())->toBeFalse();
});

it('sends a verification notification on request for an unverified user', function () {
    /** @var TestCase $this */
    Notification::fake();

    $user = HostUser::factory()->create([
        'email_verified_at' => null,
    ]);

    $response = $this->actingAs($user)
        ->postJson('/email/verification-notification');

    $response->assertStatus(202);

    Notification::assertSentTo($user, VerifyEmail::class);
});
