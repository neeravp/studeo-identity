<?php

declare(strict_types=1);

namespace Studeo\Identity;

use InvalidArgumentException;
use Laravel\Fortify\Features;
use Laravel\Fortify\RoutePath;
use Studeo\Identity\Support\PasswordConfirmation;
use Studeo\Identity\Support\RouteGroups;

/**
 * The screens that a frontend provides, as data: the route name, the path, what a request must be and the screen that follows an action. A frontend
 * builds its `web` routes from it, so that every frontend has the same names and paths; Identity registers none of them and resolves no page.
 * A guest screen keeps the name that Fortify gives it and the path that the host gave Fortify; every other screen is named `identity.screens.<key>`.
 */
final class Screens
{
    private const string PREFIX = 'identity.screens.';

    /**
     * Path, the key of Fortify's path (null for a screen that is not Fortify's), the requirements, by verb the key of the screen that follows, and what the
     * screen needs to be reachable: the route group (`credentials` for a screen whose form posts to a route of Fortify) and the Fortify feature, each null when
     * the screen needs none.
     *
     * @var array<string, array{path: string, fortify: ?string, requires: list<string>, then: array<string, string>, group: ?string, feature: ?string}>
     */
    private const array SCREENS = [
        'login' => ['path' => '/login', 'fortify' => 'login', 'requires' => ['guest'], 'then' => ['store' => 'account.profile.edit'], 'group' => 'credentials', 'feature' => null],
        'register' => ['path' => '/register', 'fortify' => 'register', 'requires' => ['guest'], 'then' => [], 'group' => 'credentials', 'feature' => 'registration'],
        'password.request' => ['path' => '/forgot-password', 'fortify' => 'password.request', 'requires' => ['guest'], 'then' => [], 'group' => 'credentials', 'feature' => 'reset-passwords'],
        'password.reset' => ['path' => '/reset-password/{token}', 'fortify' => 'password.reset', 'requires' => ['guest'], 'then' => [], 'group' => 'credentials', 'feature' => 'reset-passwords'],
        'two-factor.login' => ['path' => '/two-factor-challenge', 'fortify' => 'two-factor.login', 'requires' => ['guest', 'pending-login'], 'then' => [], 'group' => 'credentials', 'feature' => 'two-factor-authentication'],
        'verification.notice' => ['path' => '/email/verify', 'fortify' => 'verification.notice', 'requires' => ['auth'], 'then' => [], 'group' => 'credentials', 'feature' => 'email-verification'],
        'password.confirm' => ['path' => '/user/confirm-password', 'fortify' => 'password.confirm', 'requires' => ['auth'], 'then' => [], 'group' => 'credentials', 'feature' => null],
        'account.profile.edit' => ['path' => '/identity/account/profile', 'fortify' => null, 'requires' => ['auth'], 'then' => [], 'group' => null, 'feature' => null],
        'account.username.edit' => ['path' => '/identity/account/username', 'fortify' => null, 'requires' => ['auth', 'confirm'], 'then' => [], 'group' => null, 'feature' => null],
        'account.password.edit' => ['path' => '/identity/account/password', 'fortify' => null, 'requires' => ['auth', 'confirm'], 'then' => [], 'group' => 'credentials', 'feature' => 'update-passwords'],
        'account.two-factor.show' => ['path' => '/identity/account/two-factor', 'fortify' => null, 'requires' => ['auth', 'confirm'], 'then' => [], 'group' => 'credentials', 'feature' => 'two-factor-authentication'],
        'account.passkeys.index' => ['path' => '/identity/account/passkeys', 'fortify' => null, 'requires' => ['auth', 'confirm'], 'then' => [], 'group' => 'credentials', 'feature' => 'passkeys'],
        'account.sessions.index' => ['path' => '/identity/account/sessions', 'fortify' => null, 'requires' => ['auth'], 'then' => [], 'group' => null, 'feature' => null],
        'account.email.edit' => ['path' => '/identity/account/email', 'fortify' => null, 'requires' => ['auth'], 'then' => [], 'group' => null, 'feature' => null],
        'account.deletion.show' => ['path' => '/identity/account/deletion', 'fortify' => null, 'requires' => ['auth', 'confirm'], 'then' => ['destroy' => 'login'], 'group' => null, 'feature' => null],
        'admin.users.index' => ['path' => '/identity/admin/users', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => [], 'group' => null, 'feature' => null],
        'admin.users.create' => ['path' => '/identity/admin/users/create', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => ['store' => 'admin.users.index'], 'group' => null, 'feature' => null],
        'admin.users.show' => ['path' => '/identity/admin/users/{user}', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => ['destroy' => 'admin.users.index'], 'group' => null, 'feature' => null],
        'admin.roles.index' => ['path' => '/identity/admin/roles', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => [], 'group' => null, 'feature' => null],
        'admin.roles.create' => ['path' => '/identity/admin/roles/create', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => ['store' => 'admin.roles.show'], 'group' => null, 'feature' => null],
        'admin.roles.show' => ['path' => '/identity/admin/roles/{role}', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => ['destroy' => 'admin.roles.index'], 'group' => null, 'feature' => null],
        'admin.roles.edit' => ['path' => '/identity/admin/roles/{role}/edit', 'fortify' => null, 'requires' => ['auth', 'admin'], 'then' => ['update' => 'admin.roles.show'], 'group' => null, 'feature' => null],
        'owner.handover.show' => ['path' => '/identity/owner/handover', 'fortify' => null, 'requires' => ['auth', 'owner'], 'then' => ['store' => 'account.profile.edit'], 'group' => null, 'feature' => null],
        'users.roles.edit' => ['path' => '/identity/users/{user}/roles', 'fortify' => null, 'requires' => ['auth'], 'then' => [], 'group' => null, 'feature' => null],
    ];

    /**
     * @return array<string, array{name: string, path: string, requires: list<string>, then: array<string, string>}>
     */
    public static function all(): array
    {
        $screens = [];

        foreach (array_keys(self::SCREENS) as $key) {
            $screens[$key] = [
                'name' => self::name($key),
                'path' => self::path($key),
                'requires' => self::SCREENS[$key]['requires'],
                'then' => self::SCREENS[$key]['then'],
            ];
        }

        return $screens;
    }

    public static function name(string $key): string
    {
        self::screen($key);

        return self::SCREENS[$key]['fortify'] === null ? self::PREFIX.$key : $key;
    }

    public static function path(string $key): string
    {
        $screen = self::screen($key);

        return $screen['fortify'] === null ? $screen['path'] : RoutePath::for($screen['fortify'], $screen['path']);
    }

    /**
     * The middleware of the screen, in the order of its requirements.
     *
     * @return list<string>
     */
    public static function middleware(string $key): array
    {
        return array_map(fn (string $requirement): string => self::concrete($requirement), self::screen($key)['requires']);
    }

    /**
     * The key of the screen that follows a successful action (`store`, `update` or `destroy`) of a screen, or null when the user stays on it.
     */
    public static function then(string $key, string $verb): ?string
    {
        return self::screen($key)['then'][$verb] ?? null;
    }

    /**
     * The route group that the screen needs (`credentials` for a screen whose form posts to a route of Fortify), or null when it needs none.
     */
    public static function group(string $key): ?string
    {
        return self::screen($key)['group'];
    }

    /**
     * The Fortify feature that the screen needs (the value that the method of `Laravel\Fortify\Features` returns), or null when it needs none.
     */
    public static function feature(string $key): ?string
    {
        return self::screen($key)['feature'];
    }

    /**
     * Whether the screen can be reached: its route group and its Fortify feature are on. A frontend registers the route of a screen that is not available
     * never, so that the address answers 404 like the routes that the screen posts to, which Identity does not register either.
     */
    public static function available(string $key): bool
    {
        $screen = self::screen($key);

        return ($screen['group'] === null || app(RouteGroups::class)->enabled($screen['group']))
            && ($screen['feature'] === null || Features::enabled($screen['feature']));
    }

    /**
     * @return array{path: string, fortify: ?string, requires: list<string>, then: array<string, string>, group: ?string, feature: ?string}
     */
    private static function screen(string $key): array
    {
        return self::SCREENS[$key] ?? throw new InvalidArgumentException("Unknown screen [{$key}].");
    }

    private static function concrete(string $requirement): string
    {
        $guard = (string) config('fortify.guard');

        return match ($requirement) {
            'guest' => "guest:{$guard}",
            'auth' => config('fortify.auth_middleware', 'auth').":{$guard}",
            'confirm' => app(PasswordConfirmation::class)->middleware(),
            'admin' => 'identity.admin',
            'owner' => 'identity.owner',
            'pending-login' => 'identity.pending-login',
            default => throw new InvalidArgumentException("Unknown requirement [{$requirement}]."),
        };
    }
}
