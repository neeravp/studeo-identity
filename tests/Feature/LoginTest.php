<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Studeo\Identity\Actions\AuthenticateUserAction;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

it('logs in an existing user with email and password', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email' => 'alice@example.com',
        'password' => Hash::make('ValidPassword123'),
    ]);

    $response = $this->postJson('/login', [
        'login_identifier' => 'alice@example.com',
        'password' => 'ValidPassword123',
    ]);

    $response->assertSuccessful();
    $this->assertAuthenticatedAs($user);
});

it('logs in an existing user with username and password', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'password' => Hash::make('ValidPassword123'),
    ]);

    UserProfile::create([
        'user_id' => $user->getKey(),
        'username' => 'alice_username',
    ]);

    $response = $this->postJson('/login', [
        'login_identifier' => 'Alice_Username',
        'password' => 'ValidPassword123',
    ]);

    $response->assertSuccessful();
    $this->assertAuthenticatedAs($user);

    $action = app(AuthenticateUserAction::class);
    expect($action('Alice_Username', 'ValidPassword123'))->not->toBeNull();
});

it('redirects to two-factor challenge without creating a full authenticated session when two-factor is enabled', function () {
    /** @var TestCase $this */
    Event::fake([Login::class]);

    $user = HostUser::factory()->create([
        'email' => 'twofactor@example.com',
        'password' => Hash::make('ValidPassword123'),
        'two_factor_secret' => 'encrypted-secret',
        'two_factor_confirmed_at' => now(),
    ]);

    $response = $this->postJson('/login', [
        'login_identifier' => 'twofactor@example.com',
        'password' => 'ValidPassword123',
    ]);

    $response->assertSuccessful()
        ->assertJson(['two_factor' => true]);

    $this->assertGuest();
    $response->assertSessionHas('login.id', $user->getKey());
    Event::assertNotDispatched(Login::class);
});

it('signs a user out and answers with an empty body', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create();

    $this->actingAs($user);

    $response = $this->postJson('/logout');

    $response->assertNoContent();
    $this->assertGuest();
});
