<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Laravel\Fortify\Features;

it('registers the routes of a Fortify feature only when the feature is enabled', function (string $feature, array $routeNames) {
    $featureMap = [
        Features::resetPasswords() => ['password.email', 'password.update'],
        Features::registration() => ['register.store'],
        Features::emailVerification() => ['verification.verify', 'verification.send'],
        Features::updateProfileInformation() => ['user-profile-information.update'],
        Features::updatePasswords() => ['user-password.update'],
        Features::twoFactorAuthentication() => [
            'two-factor.login.store',
            'two-factor.enable',
            'two-factor.confirm',
            'two-factor.disable',
            'two-factor.qr-code',
            'two-factor.secret-key',
            'two-factor.recovery-codes',
            'two-factor.regenerate-recovery-codes',
        ],
        Features::passkeys() => [
            'passkey.login-options',
            'passkey.login',
            'passkey.confirm-options',
            'passkey.confirm',
            'passkey.registration-options',
            'passkey.store',
            'passkey.destroy',
            'identity.passkeys.index',
        ],
    ];

    $allFeatures = array_keys($featureMap);
    $featuresWithoutCurrent = array_values(array_diff($allFeatures, [$feature]));

    $originalFeatures = config('fortify.features');
    $originalRoutes = app('router')->getRoutes();

    try {
        config()->set('fortify.features', $featuresWithoutCurrent);
        app('router')->setRoutes(new RouteCollection);

        require dirname(__DIR__, 2).'/routes/identity.php';
        require dirname(__DIR__, 2).'/routes/api.php';

        $routes = app('router')->getRoutes();
        $routes->refreshNameLookups();

        foreach ($routeNames as $routeName) {
            expect($routes->getByName($routeName))->toBeNull("Route [{$routeName}] should not be registered when [{$feature}] is disabled.");
        }

        foreach ($featuresWithoutCurrent as $otherFeature) {
            foreach ($featureMap[$otherFeature] as $otherRouteName) {
                expect($routes->getByName($otherRouteName))->not->toBeNull("Route [{$otherRouteName}] should be registered when [{$otherFeature}] is enabled.");
            }
        }

        config()->set('fortify.features', $allFeatures);
        app('router')->setRoutes(new RouteCollection);

        require dirname(__DIR__, 2).'/routes/identity.php';
        require dirname(__DIR__, 2).'/routes/api.php';

        $allRegisteredRoutes = app('router')->getRoutes();
        $allRegisteredRoutes->refreshNameLookups();

        foreach ($featureMap as $f => $allFeatureRouteNames) {
            foreach ($allFeatureRouteNames as $name) {
                expect($allRegisteredRoutes->getByName($name))->not->toBeNull("Route [{$name}] should be registered when all features are enabled.");
            }
        }
    } finally {
        config()->set('fortify.features', $originalFeatures);
        $restoredRoutes = new RouteCollection;
        foreach ($originalRoutes->getRoutes() as $route) {
            $restoredRoutes->add($route);
        }
        $restoredRoutes->refreshNameLookups();
        app('router')->setRoutes($restoredRoutes);
    }
})->with([
    'resetPasswords' => [Features::resetPasswords(), ['password.email', 'password.update']],
    'registration' => [Features::registration(), ['register.store']],
    'emailVerification' => [Features::emailVerification(), ['verification.verify', 'verification.send']],
    'updateProfileInformation' => [Features::updateProfileInformation(), ['user-profile-information.update']],
    'updatePasswords' => [Features::updatePasswords(), ['user-password.update']],
    'twoFactorAuthentication' => [
        Features::twoFactorAuthentication(),
        [
            'two-factor.login.store',
            'two-factor.enable',
            'two-factor.confirm',
            'two-factor.disable',
            'two-factor.qr-code',
            'two-factor.secret-key',
            'two-factor.recovery-codes',
            'two-factor.regenerate-recovery-codes',
        ],
    ],
    'passkeys' => [
        Features::passkeys(),
        [
            'passkey.login-options',
            'passkey.login',
            'passkey.confirm-options',
            'passkey.confirm',
            'passkey.registration-options',
            'passkey.store',
            'passkey.destroy',
            'identity.passkeys.index',
        ],
    ],
]);

it('always registers login, logout and the password confirmation routes whatever the features say', function () {
    $alwaysRegisteredRoutes = [
        'login.store',
        'logout',
        'password.confirmation',
        'password.confirm.store',
    ];

    $originalFeatures = config('fortify.features');
    $originalRoutes = app('router')->getRoutes();

    try {
        config()->set('fortify.features', []);
        app('router')->setRoutes(new RouteCollection);

        require dirname(__DIR__, 2).'/routes/identity.php';
        require dirname(__DIR__, 2).'/routes/api.php';

        $routes = app('router')->getRoutes();
        $routes->refreshNameLookups();

        foreach ($alwaysRegisteredRoutes as $name) {
            expect($routes->getByName($name))->not->toBeNull("Route [{$name}] must always be registered.");
        }
    } finally {
        config()->set('fortify.features', $originalFeatures);
        $restoredRoutes = new RouteCollection;
        foreach ($originalRoutes->getRoutes() as $route) {
            $restoredRoutes->add($route);
        }
        $restoredRoutes->refreshNameLookups();
        app('router')->setRoutes($restoredRoutes);
    }
});
