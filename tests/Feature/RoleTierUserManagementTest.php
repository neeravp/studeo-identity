<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\Tiers;

beforeEach(function () {
    Tiers::configure();
});

function managementUser(string $kind): HostUser
{
    return match ($kind) {
        'owner' => Tiers::owner(),
        'global' => Tiers::globalAdmin('global-one'),
        'other-global' => Tiers::globalAdmin('global-two'),
        'domain' => Tiers::domainAdmin('forum'),
        'ordinary' => Tiers::ordinary(),
        'none' => Tiers::user(),
        default => throw new InvalidArgumentException("Unknown kind [{$kind}]"),
    };
}

it('lets the owner and the global admin suspend, delete and change the email of a user strictly below, and no one else', function (string $actor, string $target, bool $allowed) {
    $actorUser = managementUser($actor);
    $targetUser = managementUser($target);

    foreach (['identity.suspend-user', 'identity.delete-user', 'identity.change-user-email'] as $ability) {
        expect(Gate::forUser($actorUser)->allows($ability, $targetUser))->toBe($allowed, "{$actor} on {$target}: {$ability}");
    }
})->with([
    'owner on a global admin' => ['owner', 'global', true],
    'owner on a domain admin' => ['owner', 'domain', true],
    'owner on an ordinary holder' => ['owner', 'ordinary', true],
    'owner on a user with no role' => ['owner', 'none', true],
    'global on a domain admin' => ['global', 'domain', true],
    'global on an ordinary holder' => ['global', 'ordinary', true],
    'global on a user with no role' => ['global', 'none', true],
    'global on another global admin' => ['global', 'other-global', false],
    'global on the owner' => ['global', 'owner', false],
    'domain admin on an ordinary user' => ['domain', 'ordinary', false],
    'domain admin on a user with no role' => ['domain', 'none', false],
    'ordinary holder on a user with no role' => ['ordinary', 'none', false],
    'a user with no role on a user with no role' => ['none', 'none', false],
]);

it('refuses everybody to act on themselves', function (string $kind) {
    $user = managementUser($kind);

    foreach (['identity.suspend-user', 'identity.delete-user', 'identity.change-user-email'] as $ability) {
        expect(Gate::forUser($user)->allows($ability, $user))->toBeFalse();
    }
})->with(['owner', 'global', 'domain']);
