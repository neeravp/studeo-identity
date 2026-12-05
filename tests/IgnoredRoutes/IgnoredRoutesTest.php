<?php

declare(strict_types=1);

use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Http\Middleware\EnsureUserIsNotSuspended;

it('registers no route of an ignored group', function (string $name) {
    expect(Route::has($name))->toBeFalse();
})->with([
    'sign-in' => ['login.store'],
    'sign-out' => ['logout'],
    'administrator routes' => ['identity.admin.users.store'],
]);

it('registers the routes of a group that is not ignored', function () {
    expect(Route::has('identity.profile.show'))->toBeTrue();
});

it('keeps the middleware aliases when groups are ignored', function (string $alias) {
    expect(app('router')->getMiddleware())->toHaveKey($alias);
})->with(['role', 'identity.admin', 'identity.assignable-role', 'identity.pending-login', 'identity.refuse-suspended-reset']);

it('keeps the suspension check and the session guard in the web group when groups are ignored', function () {
    $web = app('router')->getMiddlewareGroups()['web'] ?? [];

    expect($web)->toContain(EnsureUserIsNotSuspended::class)
        ->and($web)->toContain(AuthenticateSession::class);
});
