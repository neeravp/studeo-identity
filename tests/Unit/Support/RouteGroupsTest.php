<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Studeo\Identity\Identity;
use Studeo\Identity\Support\RouteGroups;

/**
 * @param  array<string, mixed>  $routes
 */
function routeGroupsFor(array $routes): RouteGroups
{
    return new RouteGroups(new Repository(['identity' => ['routes' => $routes]]));
}

it('answers whether a group is enabled from the configuration', function () {
    $groups = routeGroupsFor(['credentials' => true, 'account' => false, 'api' => ['account' => false, 'admin' => true]]);

    expect($groups->enabled('credentials'))->toBeTrue()
        ->and($groups->enabled('account'))->toBeFalse()
        ->and($groups->enabled('api.admin'))->toBeTrue();
});

it('refuses a group that does not exist', function () {
    $groups = routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true]]);

    expect(fn () => $groups->enabled('billing'))
        ->toThrow(InvalidArgumentException::class, 'Unknown route group [billing]');
});

it('refuses a value that is not true or false', function () {
    $groups = routeGroupsFor(['credentials' => 'yes', 'account' => true, 'api' => ['account' => true, 'admin' => true]]);

    expect(fn () => $groups->enabled('credentials'))
        ->toThrow(InvalidArgumentException::class, 'must be true or false');
});

it('refuses a group of the configuration that does not exist', function () {
    $groups = routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true], 'billing' => true]);

    expect(fn () => $groups->enabled('credentials'))
        ->toThrow(InvalidArgumentException::class, 'Unknown route group in [identity.routes]');
});

it('refuses a group that the configuration leaves out', function () {
    $groups = routeGroupsFor(['credentials' => true, 'api' => ['account' => true, 'admin' => true]]);

    expect(fn () => $groups->enabled('account'))
        ->toThrow(InvalidArgumentException::class, 'must be true or false');
});

beforeEach(fn () => Identity::flushState());
afterEach(fn () => Identity::flushState());

it('keeps a group off that a frontend ignored, and the other groups as the configuration says', function () {
    Identity::ignoreRoutes('credentials');
    $groups = routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => false]]);

    expect($groups->enabled('credentials'))->toBeFalse()
        ->and($groups->enabled('account'))->toBeTrue()
        ->and($groups->enabled('api.admin'))->toBeFalse();
});

it('adds the groups of every call and accepts a group twice', function () {
    Identity::ignoreRoutes('credentials');
    Identity::ignoreRoutes('api.admin', 'api.admin');
    $groups = routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true]]);

    expect($groups->enabled('credentials'))->toBeFalse()
        ->and($groups->enabled('account'))->toBeTrue()
        ->and($groups->enabled('api.admin'))->toBeFalse();
});

it('refuses a call that names no group', function () {
    expect(fn () => Identity::ignoreRoutes())
        ->toThrow(InvalidArgumentException::class, 'Name at least one route group to ignore.');
});

it('refuses a group that does not exist, and ignores none of the groups of that call', function () {
    expect(fn () => Identity::ignoreRoutes('credentials', 'billing'))
        ->toThrow(InvalidArgumentException::class, 'Unknown route group [billing]');

    expect(routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true]])->enabled('credentials'))->toBeTrue();
});

it('refuses a call that comes after Identity has registered its routes, and ignores nothing', function () {
    $groups = routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true]]);
    $groups->enabled('account');

    expect(fn () => Identity::ignoreRoutes('credentials'))
        ->toThrow(LogicException::class, 'call Identity::ignoreRoutes() in the register method of a provider');

    expect($groups->enabled('credentials'))->toBeTrue();
});

it('forgets what was ignored and allows a call again when the state is flushed', function () {
    Identity::ignoreRoutes('api.admin');
    $groups = routeGroupsFor(['credentials' => true, 'account' => true, 'api' => ['account' => true, 'admin' => true]]);
    expect($groups->enabled('api.admin'))->toBeFalse();

    Identity::flushState();
    Identity::ignoreRoutes('account');

    expect($groups->enabled('api.admin'))->toBeTrue()
        ->and($groups->enabled('account'))->toBeFalse();
});
