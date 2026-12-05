<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\Support\Tiers;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks a route that is not on the allow-list of the second factor, as the given user; the route
 * answers 501 in the suite when nothing refuses it first.
 *
 * @return TestResponse<Response>
 */
function secondFactorProbe(TestCase $test, HostUser $user): TestResponse
{
    config()->set('identity.owner_role', 'admin');

    return $test->actingAs($user, (string) config('fortify.guard'))->getJson(ApiPath::of('/identity/sessions'));
}

function secondFactorHolder(?string $roleSlug): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    if ($roleSlug !== null) {
        Role::firstOrCreate(['slug' => $roleSlug], ['name' => ucfirst($roleSlug)])->users()->attach($user->getKey());
    }

    return $user;
}

it('does not restrict a user without a second factor when the requirement is false', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', false);

    expect(secondFactorProbe($this, secondFactorHolder('admin'))->getStatusCode())->not->toBe(428);
});

it('restricts every user without a second factor when the requirement is true, and no other', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', true);
    $enrolled = secondFactorHolder(null);
    $enrolled->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();

    $refused = secondFactorProbe($this, secondFactorHolder(null));

    expect($refused->getStatusCode())->toBe(428)
        ->and($refused->json('code'))->toBe('two_factor_required')
        ->and(secondFactorProbe($this, $enrolled)->getStatusCode())->not->toBe(428);
});

it('restricts a holder of the owner role without a second factor when the requirement is admins', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');

    expect(secondFactorProbe($this, secondFactorHolder('admin'))->getStatusCode())->toBe(428);
});

it('does not restrict a user without the owner role when the requirement is admins', function (?string $slug) {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');

    expect(secondFactorProbe($this, secondFactorHolder($slug))->getStatusCode())->not->toBe(428);
})->with([
    'another role' => ['editor'],
    'no role' => [null],
]);

it('ends the restriction of an owner role holder who confirms a secret', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');
    $user = secondFactorHolder('admin');

    expect(secondFactorProbe($this, $user)->getStatusCode())->toBe(428);

    $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();

    expect(secondFactorProbe($this, $user)->getStatusCode())->not->toBe(428);
});

it('ends the restriction of an owner role holder who registers a passkey', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');
    $user = secondFactorHolder('admin');

    expect(secondFactorProbe($this, $user)->getStatusCode())->toBe(428);

    $user->passkeys()->create([
        'name' => 'Second Factor Key',
        'credential_id' => 'cred-second-factor-http',
        'credential' => ['type' => 'public-key'],
    ]);

    expect(secondFactorProbe($this, $user)->getStatusCode())->not->toBe(428);
});

it('restricts the owner, a global admin and every domain admin without a second factor when the requirement is admins, and no ordinary user', function (string $kind, bool $restricted) {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');
    $user = match ($kind) {
        'owner' => Tiers::owner(),
        'global' => Tiers::globalAdmin(),
        'domain' => Tiers::domainAdmin('forum'),
        'ordinary' => Tiers::ordinary(),
        'none' => Tiers::user(),
        default => throw new InvalidArgumentException("Unknown kind [{$kind}]"),
    };

    $status = secondFactorProbe($this, $user)->getStatusCode();

    expect($status === 428)->toBe($restricted);
})->with([
    'owner' => ['owner', true],
    'global admin' => ['global', true],
    'domain admin' => ['domain', true],
    'ordinary holder' => ['ordinary', false],
    'no role' => ['none', false],
]);

it('lets an enrolled global admin and domain admin through when the requirement is admins', function (string $kind) {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');
    $user = $kind === 'global' ? Tiers::globalAdmin() : Tiers::domainAdmin('forum');
    $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();

    expect(secondFactorProbe($this, $user)->getStatusCode())->not->toBe(428);
})->with(['global', 'domain']);
