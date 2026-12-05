<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Laravel\Fortify\Features;
use Studeo\Identity\Screens;

/**
 * Each screen that depends on a route group or a Fortify feature, with the group, the feature and the route that its form, or its capability, needs.
 *
 * @return array<string, array{group: ?string, feature: ?string, route: string}>
 */
function screenNeeds(): array
{
    return [
        'login' => ['group' => 'credentials', 'feature' => null, 'route' => 'login.store'],
        'password.confirm' => ['group' => 'credentials', 'feature' => null, 'route' => 'password.confirm.store'],
        'register' => ['group' => 'credentials', 'feature' => Features::registration(), 'route' => 'register.store'],
        'password.request' => ['group' => 'credentials', 'feature' => Features::resetPasswords(), 'route' => 'password.email'],
        'password.reset' => ['group' => 'credentials', 'feature' => Features::resetPasswords(), 'route' => 'password.update'],
        'verification.notice' => ['group' => 'credentials', 'feature' => Features::emailVerification(), 'route' => 'verification.send'],
        'two-factor.login' => ['group' => 'credentials', 'feature' => Features::twoFactorAuthentication(), 'route' => 'two-factor.login.store'],
        'account.two-factor.show' => ['group' => 'credentials', 'feature' => Features::twoFactorAuthentication(), 'route' => 'two-factor.enable'],
        'account.passkeys.index' => ['group' => 'credentials', 'feature' => Features::passkeys(), 'route' => 'passkey.store'],
        'account.password.edit' => ['group' => 'credentials', 'feature' => Features::updatePasswords(), 'route' => 'user-password.update'],
    ];
}

/**
 * The names of the routes of Identity for a configuration of the features and of the groups.
 *
 * @param  list<string>  $features
 * @return list<string>
 */
function routeNamesWith(array $features, bool $credentials): array
{
    $original = ['features' => config('fortify.features'), 'credentials' => config('identity.routes.credentials'), 'routes' => app('router')->getRoutes()];

    try {
        config()->set('fortify.features', $features);
        config()->set('identity.routes.credentials', $credentials);
        app('router')->setRoutes(new RouteCollection);

        require dirname(__DIR__, 2).'/routes/identity.php';

        app('router')->getRoutes()->refreshNameLookups();

        return array_values(array_filter(array_map(fn ($route): ?string => $route->getName(), app('router')->getRoutes()->getRoutes())));
    } finally {
        config()->set('fortify.features', $original['features']);
        config()->set('identity.routes.credentials', $original['credentials']);

        $restored = new RouteCollection;

        foreach ($original['routes']->getRoutes() as $route) {
            $restored->add($route);
        }

        app('router')->setRoutes($restored);
        app('router')->getRoutes()->refreshNameLookups();
    }
}

it('names the group and the feature that each screen depends on, and none for the screens that call Actions', function () {
    foreach (Screens::all() as $key => $screen) {
        $needs = screenNeeds()[$key] ?? null;

        expect(Screens::group($key))->toBe($needs['group'] ?? null, "Group of [{$key}].")
            ->and(Screens::feature($key))->toBe($needs['feature'] ?? null, "Feature of [{$key}].");
    }
});

it('has every screen available when every group and every feature is on', function () {
    foreach (array_keys(Screens::all()) as $key) {
        expect(Screens::available($key))->toBeTrue("Screen [{$key}].");
    }
});

it('takes a screen away when its feature is off, and no other', function () {
    $all = config('fortify.features');

    foreach (screenNeeds() as $key => $needs) {
        if ($needs['feature'] === null) {
            continue;
        }

        config()->set('fortify.features', array_values(array_diff($all, [$needs['feature']])));

        expect(Screens::available($key))->toBeFalse("Screen [{$key}] without [{$needs['feature']}].");

        foreach (screenNeeds() as $other => $otherNeeds) {
            if ($otherNeeds['feature'] !== $needs['feature']) {
                expect(Screens::available($other))->toBeTrue("Screen [{$other}] without [{$needs['feature']}].");
            }
        }
    }

    config()->set('fortify.features', $all);
});

it('takes the screens of the credentials away when the group is off, and leaves the account and administrator screens', function () {
    config()->set('identity.routes.credentials', false);

    foreach (array_keys(Screens::all()) as $key) {
        expect(Screens::available($key))->toBe(Screens::group($key) !== 'credentials', "Screen [{$key}].");
    }
});

it('makes a screen unavailable exactly when the route that its form posts to is absent', function () {
    $all = config('fortify.features');

    foreach (screenNeeds() as $key => $needs) {
        expect(in_array($needs['route'], routeNamesWith($all, true), true))->toBeTrue("Route of [{$key}] with everything on.");

        if ($needs['feature'] !== null) {
            $without = array_values(array_diff($all, [$needs['feature']]));

            expect(in_array($needs['route'], routeNamesWith($without, true), true))->toBeFalse("Route of [{$key}] without [{$needs['feature']}].");
        }

        expect(in_array($needs['route'], routeNamesWith($all, false), true))->toBeFalse("Route of [{$key}] without the credentials.");
    }
});

it('refuses a screen that does not exist', function (string $call) {
    expect(fn () => Screens::$call('billing.index'))->toThrow(InvalidArgumentException::class, 'Unknown screen [billing.index]');
})->with(['group', 'feature', 'available']);
