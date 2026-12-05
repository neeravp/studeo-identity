<?php

declare(strict_types=1);

use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

function apiGuardUser(?string $suspendedAt = null, ?string $changeRequiredAt = null): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'token_user_'.$user->getKey(),
        'suspended_at' => $suspendedAt,
        'password_change_required_at' => $changeRequiredAt,
    ]);

    return $user;
}

it('answers a request that the token guard authenticates', function () {
    /** @var TestCase $this */
    $user = apiGuardUser();

    $this->getJson(ApiPath::of('/identity/profile'), ['X-Test-User' => (string) $user->getKey()])->assertOk();
});

it('answers 401 to a request that carries no token, whatever the client asked for', function () {
    /** @var TestCase $this */
    $this->get(ApiPath::of('/identity/profile'))->assertUnauthorized();
});

it('refuses a suspended user whom the token guard authenticates', function () {
    /** @var TestCase $this */
    $user = apiGuardUser(suspendedAt: now()->toISOString());

    $this->getJson(ApiPath::of('/identity/profile'), ['X-Test-User' => (string) $user->getKey()])
        ->assertForbidden()
        ->assertJson(['message' => __('Your account is suspended.')]);
});

it('restricts a user who must change the password and whom the token guard authenticates', function () {
    /** @var TestCase $this */
    $user = apiGuardUser(changeRequiredAt: now()->toISOString());

    $this->getJson(ApiPath::of('/identity/profile'), ['X-Test-User' => (string) $user->getKey()])
        ->assertStatus(428)
        ->assertJson(['code' => 'password_change_required']);
});

it('answers 423 to a token client on a route that needs the confirmation of the password, because there is no session', function () {
    /** @var TestCase $this */
    $user = apiGuardUser();

    $this->putJson(ApiPath::of('/identity/username'), ['username' => 'new_token_name'], ['X-Test-User' => (string) $user->getKey()])
        ->assertStatus(423)
        ->assertJson(['message' => __('Password confirmation needs a session.')]);
});
