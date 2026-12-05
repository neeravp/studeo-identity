<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Studeo\Identity\Actions\DeleteAccountAction;
use Studeo\Identity\Actions\DeleteUserAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
});

function deletionResetTokenTestAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());

    return $admin;
}

function deletionResetTokenTestUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'del_reset_token_'.$user->getKey(),
    ]);

    return $user;
}

it('deletes the reset token of a user deleted by an administrator and keeps the token of another user', function () {
    /** @var TestCase $this */
    $admin = deletionResetTokenTestAdmin();
    $first = deletionResetTokenTestUser();
    $second = deletionResetTokenTestUser();

    $firstEmail = (string) $first->getAttribute('email');
    $secondEmail = (string) $second->getAttribute('email');

    Password::createToken($first);
    Password::createToken($second);

    expect(DB::table('password_reset_tokens')->where('email', $firstEmail)->exists())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', $secondEmail)->exists())->toBeTrue();

    app(DeleteUserAction::class)($admin, $first);

    expect(HostUser::query()->whereKey($first->getKey())->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $firstEmail)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $secondEmail)->exists())->toBeTrue();
});

it('deletes the reset token of an account its owner deletes and keeps the token of another user', function () {
    /** @var TestCase $this */
    $first = deletionResetTokenTestUser();
    $second = deletionResetTokenTestUser();

    $firstEmail = (string) $first->getAttribute('email');
    $secondEmail = (string) $second->getAttribute('email');

    Password::createToken($first);
    Password::createToken($second);

    expect(DB::table('password_reset_tokens')->where('email', $firstEmail)->exists())->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', $secondEmail)->exists())->toBeTrue();

    app(DeleteAccountAction::class)($first, $first);

    expect(HostUser::query()->whereKey($first->getKey())->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $firstEmail)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $secondEmail)->exists())->toBeTrue();
});
