<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;

/**
 * @return array<string, list<string>>
 */
function routeGroupNames(): array
{
    return [
        'credentials' => ['login.store', 'logout', 'register.store', 'password.email', 'two-factor.enable', 'passkey.login'],
        'account' => ['identity.email-change.confirm', 'identity.email-change.cancel'],
        'api.account' => ['identity.passkeys.index', 'identity.profile.show', 'identity.profile.update', 'identity.profile.avatar.update', 'identity.profile.avatar.destroy', 'identity.username.update', 'identity.sessions.index', 'identity.sessions.destroy-others', 'identity.account.destroy', 'identity.email-change.destroy'],
        'api.admin' => ['identity.admin.users.store', 'identity.admin.roles.index', 'identity.users.roles.assign', 'identity.assignable-roles.index'],
    ];
}

/**
 * @param  array<string, mixed>  $groups
 * @return list<string>
 */
function routeGroupsRegisteredNames(array $groups): array
{
    $originalGroups = config('identity.routes');
    $originalRoutes = app('router')->getRoutes();

    try {
        config()->set('identity.routes', $groups);
        app('router')->setRoutes(new RouteCollection);

        require dirname(__DIR__, 2).'/routes/identity.php';
        require dirname(__DIR__, 2).'/routes/api.php';

        $routes = app('router')->getRoutes();
        $routes->refreshNameLookups();

        $registered = [];

        foreach (routeGroupNames() as $names) {
            foreach ($names as $name) {
                if ($routes->getByName($name) !== null) {
                    $registered[] = $name;
                }
            }
        }

        return $registered;
    } finally {
        config()->set('identity.routes', $originalGroups);
        $restoredRoutes = new RouteCollection;
        foreach ($originalRoutes->getRoutes() as $route) {
            $restoredRoutes->add($route);
        }
        $restoredRoutes->refreshNameLookups();
        app('router')->setRoutes($restoredRoutes);
    }
}

/**
 * @return array<string, mixed>
 */
function routeGroupsConfiguration(?string $off = null): array
{
    $on = ['credentials' => true, 'account' => true, 'api.account' => true, 'api.admin' => true];

    if ($off !== null) {
        $on[$off] = false;
    }

    return ['credentials' => $on['credentials'], 'account' => $on['account'], 'api' => ['account' => $on['api.account'], 'admin' => $on['api.admin']]];
}

it('registers the routes of a group only when the group is enabled', function (string $group) {
    $registered = routeGroupsRegisteredNames(routeGroupsConfiguration($group));

    foreach (routeGroupNames() as $name => $names) {
        if ($name === $group) {
            expect(array_intersect($names, $registered))->toBe([]);
        } else {
            expect(array_values(array_intersect($names, $registered)))->toBe($names);
        }
    }
})->with(['credentials', 'account', 'api.account', 'api.admin']);

it('registers the routes of every group when every group is enabled', function () {
    $registered = routeGroupsRegisteredNames(routeGroupsConfiguration());

    expect($registered)->toBe(array_merge(...array_values(routeGroupNames())));
});

it('keeps the middleware aliases when every group is switched off', function () {
    $registered = routeGroupsRegisteredNames(['credentials' => false, 'account' => false, 'api' => ['account' => false, 'admin' => false]]);

    expect($registered)->toBe([])
        ->and(array_keys(app('router')->getMiddleware()))->toContain('role', 'identity.admin', 'identity.assignable-role', 'identity.json', 'identity.confirm');
});

it('has every group switched on in the shipped configuration', function () {
    expect(config('identity.routes'))->toBe(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true]]);
});
