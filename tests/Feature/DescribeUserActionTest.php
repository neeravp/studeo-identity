<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Studeo\Identity\Actions\DescribeUserAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

it('refuses a signed-in user who does not hold the administrator role', function () {
    $user = HostUser::factory()->create();

    expect(fn () => app(DescribeUserAction::class)($user, HostUser::factory()->create(), null, []))->toThrow(AuthorizationException::class);
});

it('describes a user from the profile and the roles it is given', function () {
    $admin = HostUser::factory()->create();
    Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->users()->attach($admin->getKey());
    $user = HostUser::factory()->create(['name' => 'Beatrice']);
    $profile = UserProfile::factory()->create(['user_id' => $user->getKey(), 'username' => 'bea']);

    $item = app(DescribeUserAction::class)($admin, $user, $profile, ['writer']);

    expect($item->name)->toBe('Beatrice')
        ->and($item->username)->toBe('bea')
        ->and($item->roles)->toBe(['writer']);
});
