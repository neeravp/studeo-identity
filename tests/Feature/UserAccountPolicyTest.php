<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('allows a user to update their own account details', function () {
    $user = HostUser::factory()->create();

    expect(Gate::forUser($user)->check('identity.update-account-details', $user))->toBeTrue();
});

it('denies updating the account details of another user', function () {
    $user = HostUser::factory()->create();
    $other = HostUser::factory()->create();

    expect(Gate::forUser($user)->check('identity.update-account-details', $other))->toBeFalse();
});

it('allows a user to update their own password', function () {
    $user = HostUser::factory()->create();

    expect(Gate::forUser($user)->check('identity.update-password', $user))->toBeTrue();
});

it('denies updating the password of another user', function () {
    $user = HostUser::factory()->create();
    $other = HostUser::factory()->create();

    expect(Gate::forUser($user)->check('identity.update-password', $other))->toBeFalse();
});

it('registers the account abilities with the gate without a policy for the host user model', function () {
    expect(Gate::has('identity.update-account-details'))->toBeTrue()
        ->and(Gate::has('identity.update-password'))->toBeTrue()
        ->and(Gate::getPolicyFor(HostUser::class))->toBeNull();
});
