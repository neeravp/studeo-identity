<?php

declare(strict_types=1);

use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Support\SecondFactor;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('counts a secret as a second factor only when it is set and confirmed', function (?string $secret, bool $confirmed, bool $expected) {
    $user = (new HostUser)->forceFill([
        'two_factor_secret' => $secret,
        'two_factor_confirmed_at' => $confirmed ? now() : null,
    ]);

    expect(SecondFactor::hasConfirmedSecret($user))->toBe($expected);
})->with([
    'confirmed secret' => ['secret', true, true],
    'unconfirmed secret' => ['secret', false, false],
    'confirmation without secret' => [null, true, false],
    'nothing' => [null, false, false],
]);

it('counts a passkey as a second factor for the user who owns it only', function () {
    /** @var HostUser $owner */
    $owner = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $owner->passkeys()->create([
        'name' => 'Second Factor Key',
        'credential_id' => 'cred-second-factor-model',
        'credential' => ['type' => 'public-key'],
    ]);

    expect(SecondFactor::hasPasskey($owner))->toBeTrue()
        ->and(SecondFactor::isEnrolled($owner))->toBeTrue()
        ->and(SecondFactor::hasPasskey($other))->toBeFalse()
        ->and(SecondFactor::isEnrolled($other))->toBeFalse();
});

it('tells whether a user holds the owner role', function () {
    config()->set('identity.owner_role', 'admin');
    $tiers = app(RoleHierarchy::class);
    $holders = [];

    foreach (['admin', 'auditor', 'editor', null] as $slug) {
        /** @var HostUser $user */
        $user = HostUser::factory()->create();

        if ($slug !== null) {
            Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->users()->attach($user->getKey());
        }

        $holders[(string) $slug] = $tiers->isOwner($user);
    }

    expect($holders)->toBe(['admin' => true, 'auditor' => false, 'editor' => false, '' => false]);
});
