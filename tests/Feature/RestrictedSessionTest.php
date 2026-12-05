<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\RouteSweep;
use Studeo\Identity\Tests\TestCase;

/**
 * Calls every route that needs a signed-in user as the given user and sorts the routes by answer.
 *
 * @return array{names: list<string>, notRefused: list<string>, wrongCode: list<string>}
 */
function restrictedSweepRun(TestCase $test, HostUser $user, string $code, bool $withoutPasskey = false): array
{
    config()->set('identity.owner_role', 'admin');

    foreach (array_keys((array) config('identity.rate_limits')) as $limiter) {
        config()->set("identity.rate_limits.{$limiter}.attempts", 1000);
    }

    Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->users()->attach($user->getKey());
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor']);

    $keyOwner = $withoutPasskey ? HostUser::factory()->create() : $user;
    $passkey = $keyOwner->passkeys()->create([
        'name' => 'Restricted Sweep Key',
        'credential_id' => 'cred-restricted-sweep-'.$code,
        'credential' => ['type' => 'public-key'],
    ]);

    $names = [];
    $notRefused = [];
    $wrongCode = [];

    foreach (RouteSweep::authRoutes() as $route) {
        $name = (string) $route->getName();
        $names[] = $name;

        Auth::forgetGuards();
        $test->flushSession();
        $test->actingAs($user, (string) config('fortify.guard'));

        $response = $test->json($route->methods()[0], RouteSweep::uri($route, $user, $passkey));

        if ($response->getStatusCode() !== 428) {
            $notRefused[] = $name;
        } elseif ($response->json('code') !== $code) {
            $wrongCode[] = $name;
        }
    }

    sort($notRefused);

    return ['names' => $names, 'notRefused' => $notRefused, 'wrongCode' => $wrongCode];
}

/**
 * Routes of the sweep that every restriction test expects to exist.
 *
 * @return list<string>
 */
function restrictedSweepRequiredNames(): array
{
    return [
        'logout',
        'password.confirm.store',
        'password.confirmation',
        'user-password.update',
        'passkey.destroy',
        'identity.profile.show',
        'identity.sessions.destroy-others',
        'identity.account.destroy',
        'identity.admin.users.suspend',
        'identity.admin.roles.show',
        'identity.users.roles.assign',
        'identity.assignable-roles.index',
        'identity.email-change.confirm',
        'identity.email-change.destroy',
        'two-factor.disable',
        'two-factor.enable',
        'passkey.store',
        'verification.send',
        'verification.verify',
        'user-profile-information.update',
    ];
}

it('refuses a user who must change the password on every signed-in route except the allowed ones', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'restricted_sweep',
        'password_change_required_at' => now(),
    ]);

    $result = restrictedSweepRun($this, $user, 'password_change_required');

    expect($result['names'])->not->toBeEmpty()
        ->and(array_values(array_diff(restrictedSweepRequiredNames(), $result['names'])))->toBe([])
        ->and($result['notRefused'])->toBe(['logout', 'password.confirm.store', 'password.confirmation', 'user-password.update'])
        ->and($result['wrongCode'])->toBe([]);
});

it('refuses a user who must verify the email address on every signed-in route except the allowed ones', function () {
    /** @var TestCase $this */
    /** @var HostUser $user */
    $user = HostUser::factory()->unverified()->create();
    UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => 'restricted_email_sweep']);

    $result = restrictedSweepRun($this, $user, 'email_verification_required');

    expect($result['names'])->not->toBeEmpty()
        ->and(array_values(array_diff(restrictedSweepRequiredNames(), $result['names'])))->toBe([])
        ->and($result['notRefused'])->toBe([
            'identity.email-change.confirm',
            'identity.email-change.destroy',
            'identity.profile.show',
            'logout',
            'password.confirm.store',
            'password.confirmation',
            'user-profile-information.update',
            'verification.send',
            'verification.verify',
        ])
        ->and($result['wrongCode'])->toBe([]);
});

it('refuses a holder of the owner role without a second factor on every signed-in route except the allowed ones', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => 'restricted_factor_sweep']);

    $result = restrictedSweepRun($this, $user, 'two_factor_required', withoutPasskey: true);

    expect($result['names'])->not->toBeEmpty()
        ->and(array_values(array_diff(restrictedSweepRequiredNames(), $result['names'])))->toBe([])
        ->and($result['notRefused'])->toBe([
            'identity.passkeys.index',
            'identity.profile.show',
            'logout',
            'passkey.confirm',
            'passkey.confirm-options',
            'passkey.registration-options',
            'passkey.store',
            'password.confirm.store',
            'password.confirmation',
            'two-factor.confirm',
            'two-factor.enable',
            'two-factor.qr-code',
            'two-factor.recovery-codes',
            'two-factor.regenerate-recovery-codes',
            'two-factor.secret-key',
        ])
        ->and($result['wrongCode'])->toBe([]);
});

it('names the password change before the second factor and the second factor before the email address', function () {
    /** @var TestCase $this */
    config()->set('identity.require_second_factor', 'admins');
    /** @var HostUser $both */
    $both = HostUser::factory()->unverified()->create();
    UserProfile::query()->create([
        'user_id' => $both->getKey(),
        'username' => 'restricted_order_password',
        'password_change_required_at' => now(),
    ]);
    /** @var HostUser $factorAndEmail */
    $factorAndEmail = HostUser::factory()->unverified()->create();
    UserProfile::query()->create(['user_id' => $factorAndEmail->getKey(), 'username' => 'restricted_order_factor']);

    $first = restrictedSweepRun($this, $both, 'password_change_required', withoutPasskey: true);
    $second = restrictedSweepRun($this, $factorAndEmail, 'two_factor_required', withoutPasskey: true);

    expect($first['wrongCode'])->toBe([])
        ->and($first['notRefused'])->toBe(['logout', 'password.confirm.store', 'password.confirmation', 'user-password.update'])
        ->and($second['wrongCode'])->toBe([])
        ->and($second['notRefused'])->not->toContain('verification.send');
});
