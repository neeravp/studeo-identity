<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Tests\TestCase;

it('registers a user through the register route and answers with an empty created response', function () {
    /** @var TestCase $this */
    $response = $this->postJson('/register', [
        'name' => 'Test User',
        'email' => 'route_user@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]);

    $response->assertCreated();
    expect($response->json())->toBe('')
        ->and(DB::table('users')->where('email', 'route_user@example.com')->exists())->toBeTrue();
    $this->assertAuthenticated();
});

it('dispatches the registered event on registration', function () {
    /** @var TestCase $this */
    Event::fake([Registered::class]);

    $this->postJson('/register', [
        'name' => 'Event User',
        'email' => 'event_user@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]);

    Event::assertDispatched(Registered::class);
});

it('answers 429 when registration attempts pass the configured limit', function () {
    /** @var TestCase $this */
    config()->set('identity.rate_limits.register', [
        'attempts' => 2,
        'decay_seconds' => 600,
    ]);

    $this->postJson('/register', [
        'name' => 'User One',
        'email' => 'user1@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertCreated();

    Auth::logout();
    $this->flushSession();
    Auth::forgetGuards();

    $this->postJson('/register', [
        'name' => 'User Two',
        'email' => 'user2@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertCreated();

    Auth::logout();
    $this->flushSession();
    Auth::forgetGuards();

    $this->postJson('/register', [
        'name' => 'User Three',
        'email' => 'user3@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ])->assertStatus(429);
});
