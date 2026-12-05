<?php

declare(strict_types=1);

use Laravel\Fortify\Fortify;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUserWithoutLoginIdentifier;
use Studeo\Identity\Tests\TestCase;

it('gives the user model an accessor login_identifier that returns the email address and keeps it out of the array form', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'email' => 'alice@example.com',
    ]);

    expect($user->login_identifier)->toBe('alice@example.com');
    expect($user->toArray())->not->toHaveKey('login_identifier');
});

it('names the sign-in field login_identifier', function () {
    /** @var TestCase $this */
    expect(Fortify::username())->toBe('login_identifier');
});

it('refuses a sign-in that sends only the old field name login, with a validation error under login_identifier', function () {
    /** @var TestCase $this */
    HostUser::factory()->create([
        'email' => 'alice@example.com',
    ]);

    $response = $this->postJson('/login', [
        'login' => 'alice@example.com',
        'password' => 'password',
    ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['login_identifier']);
    $this->assertGuest();
});

it('refuses a user model that has no login_identifier accessor at the first sign-in attempt, and names the trait', function () {
    /** @var TestCase $this */
    config(['identity.user_model' => HostUserWithoutLoginIdentifier::class]);
    call_user_func([$this, 'withoutExceptionHandling']);

    expect(fn () => $this->postJson('/login', [
        'login_identifier' => 'nobody@example.com',
        'password' => 'password',
    ]))->toThrow(RuntimeException::class, 'ResolvesLoginIdentifier');
});
