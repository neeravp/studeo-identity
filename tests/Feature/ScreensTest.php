<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Studeo\Identity\Screens;

it('gives the guest screens the names and the paths of Fortify and the others the prefix of the screens', function () {
    $guest = ['login' => '/login', 'register' => '/register', 'password.request' => '/forgot-password', 'password.reset' => '/reset-password/{token}', 'two-factor.login' => '/two-factor-challenge', 'verification.notice' => '/email/verify', 'password.confirm' => '/user/confirm-password'];

    foreach ($guest as $key => $path) {
        expect(Screens::name($key))->toBe($key)
            ->and(Screens::path($key))->toBe($path);
    }

    $others = array_diff(array_keys(Screens::all()), array_keys($guest));

    expect($others)->not->toBeEmpty();

    foreach ($others as $key) {
        expect(Screens::name($key))->toBe("identity.screens.{$key}");
    }
});

it('follows the path that the host gave Fortify for a guest screen, and only for a guest screen', function () {
    config()->set('fortify.paths.login', '/signin');

    expect(Screens::path('login'))->toBe('/signin')
        ->and(Screens::path('account.profile.edit'))->toBe('/identity/account/profile');
});

it('has a name and a path for every screen that no other screen and no registered route of Identity has', function () {
    $screens = Screens::all();
    $names = array_column($screens, 'name');
    $paths = array_column($screens, 'path');
    $registered = array_map(fn ($route): ?string => $route->getName(), Route::getRoutes()->getRoutes());
    $taken = array_intersect($names, array_filter($registered));
    $getPaths = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('GET', $route->methods(), true)) {
            $getPaths[] = '/'.ltrim($route->uri(), '/');
        }
    }

    expect($names)->toBe(array_values(array_unique($names)))
        ->and($paths)->toBe(array_values(array_unique($paths)))
        ->and(array_values($taken))->toBe([])
        ->and(array_values(array_intersect($paths, $getPaths)))->toBe([]);
});

it('puts the screens of the account, of the administrator and of the delegate under their paths, none under the API prefix', function () {
    $prefix = '/'.trim((string) config('identity.api.prefix'), '/').'/';

    foreach (Screens::all() as $key => $screen) {
        expect(str_starts_with($screen['path'], $prefix))->toBeFalse("Screen [{$key}] is under the API prefix.");

        if (str_starts_with($key, 'account.')) {
            expect($screen['path'])->toStartWith('/identity/account/');
        }

        if (str_starts_with($key, 'admin.')) {
            expect($screen['path'])->toStartWith('/identity/admin/');
        }

        if (str_starts_with($key, 'owner.')) {
            expect($screen['path'])->toStartWith('/identity/owner/');
        }
    }
});

it('names as the next screen of an action only a screen that exists, and only for the verbs that change something', function () {
    foreach (Screens::all() as $key => $screen) {
        foreach ($screen['then'] as $verb => $target) {
            expect(['store', 'update', 'destroy'])->toContain($verb)
                ->and(array_keys(Screens::all()))->toContain($target);
            expect(Screens::then($key, $verb))->toBe($target);
        }
    }

    expect(Screens::then('account.profile.edit', 'update'))->toBeNull()
        ->and(Screens::then('admin.roles.show', 'destroy'))->toBe('admin.roles.index')
        ->and(Screens::then('account.deletion.show', 'destroy'))->toBe('login');
});

it('sends a created user to the list of users and a created role to its page', function () {
    expect(Screens::then('admin.users.create', 'store'))->toBe('admin.users.index')
        ->and(Screens::then('admin.roles.create', 'store'))->toBe('admin.roles.show');
});

it('sends a user who signed in to the profile screen, which the host may replace in the configuration of Fortify', function () {
    expect(Screens::then('login', 'store'))->toBe('account.profile.edit');
});

it('names the middleware of a screen in the order of its requirements, for the guard and the confirmation time of the host', function () {
    $guard = (string) config('fortify.guard');

    expect(Screens::middleware('login'))->toBe(["guest:{$guard}"])
        ->and(Screens::middleware('two-factor.login'))->toBe(["guest:{$guard}", 'identity.pending-login'])
        ->and(Screens::middleware('account.profile.edit'))->toBe(["auth:{$guard}"])
        ->and(Screens::middleware('account.password.edit'))->toBe(["auth:{$guard}", 'password.confirm:,'.config('identity.confirmation_timeout')])
        ->and(Screens::middleware('admin.roles.index'))->toBe(["auth:{$guard}", 'identity.admin'])
        ->and(Screens::middleware('owner.handover.show'))->toBe(["auth:{$guard}", 'identity.owner']);
});

it('requires the password confirmation on the screens of the username, the password, the second factor, the passkeys and the deletion, and nowhere else', function () {
    $confirming = array_keys(array_filter(Screens::all(), fn (array $screen): bool => in_array('confirm', $screen['requires'], true)));

    expect($confirming)->toBe(['account.username.edit', 'account.password.edit', 'account.two-factor.show', 'account.passkeys.index', 'account.deletion.show']);
});

it('requires the administrator on every screen under the administrator path and on no other', function () {
    foreach (Screens::all() as $key => $screen) {
        expect(in_array('admin', $screen['requires'], true))->toBe(str_starts_with($screen['path'], '/identity/admin/'), "Screen [{$key}].");
    }
});

it('requires the owner on every screen under the owner path and on no other, and never together with the administrator', function () {
    $owner = array_keys(array_filter(Screens::all(), fn (array $screen): bool => in_array('owner', $screen['requires'], true)));

    expect($owner)->toBe(['owner.handover.show']);

    foreach (Screens::all() as $key => $screen) {
        expect(in_array('owner', $screen['requires'], true))->toBe(str_starts_with($screen['path'], '/identity/owner/'), "Screen [{$key}].")
            ->and(in_array('owner', $screen['requires'], true) && in_array('admin', $screen['requires'], true))->toBeFalse("Screen [{$key}].");
    }
});

it('moves the handover screen from the administrator to the owner: the old key is gone and the new one keeps the next screen', function () {
    expect(array_keys(Screens::all()))->not->toContain('admin.handover.show')
        ->and(Screens::path('owner.handover.show'))->toBe('/identity/owner/handover')
        ->and(Screens::name('owner.handover.show'))->toBe('identity.screens.owner.handover.show')
        ->and(Screens::then('owner.handover.show', 'store'))->toBe('account.profile.edit');
});

it('refuses a screen that does not exist', function (string $call) {
    expect(fn () => Screens::$call('billing.index', ...($call === 'then' ? ['store'] : [])))
        ->toThrow(InvalidArgumentException::class, 'Unknown screen [billing.index]');
})->with(['name', 'path', 'middleware', 'then']);
