# Studeo Identity for Laravel

Headless authentication, roles and profiles for Laravel, built on Fortify and Passkeys: sign-in, registration, password recovery, two-factor codes, passkeys, email verification, roles, a small profile, the list of signed-in devices and deletion of the account, all as JSON routes and Actions, with no user interface.

## Status

Published for the maintainer's own use and offered as-is under the MIT license. The version line is `0.x`: a minor release may break, so pin `^0.1`. Issues and pull requests may go unanswered; forks are welcome. Security reports go through the private reporting route in [`SECURITY.md`](SECURITY.md). The principles are in [`DESIGN.md`](DESIGN.md), the behavioural contract in [`SPEC.md`](SPEC.md) and the public classes in [`API.md`](API.md).

---

## Table of Contents

<!-- generated:contents -->
- [Status](#status)
- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Settings Identity insists on](#settings-identity-insists-on)
- [Using Identity](#using-identity)
- [Documentation](#documentation)
- [Tests](#tests)
- [License](#license)
<!-- /generated:contents -->

---

## Overview

Identity gives a Laravel application the account side of a user and is strict by default. It builds on `laravel/fortify` and `laravel/passkeys` and does not re-implement them; it wires them, tightens them, and adds roles, a profile, usernames, administrator tools, pending email changes, suspension and account deletion.

- **No user interface.** The package holds no view, component, page, stylesheet or script. Everything is reachable through routes that answer JSON (and a redirect for a browser form) and through Actions that your own code can call.
- **Frontends are separate packages.** `identity:install` can require the Livewire frontend or the Inertia with Vue frontend for you; until you install one you build the screens yourself on the routes in [`SPEC.md`](SPEC.md), or use a separately hosted single-page application with Laravel's cookie-based flow.
- **Your user model stays yours.** Identity adds traits and interfaces to the `App\Models\User` you already have, and keeps its own data in tables of its own.
- **Not a permissions engine.** Your application defines its roles and maps its own abilities to them; Identity holds none of your domain permissions.

---

## Requirements

PHP and Laravel versions are declared in `composer.json`.

- **A database that Identity is tested on:** PostgreSQL or MySQL. SQLite is not promised.
- **The `database` session driver,** if you want the list of signed-in devices and "log out other devices". With any other session driver those two routes answer that they are not implemented; everything else works on every driver.
- **A queue** for the password reset mail of your application (it must be queued, so that the answer takes the same time for a known and an unknown address). Identity queues its own mails itself.
- **The Imagick PHP extension and a disk,** for the avatar that a user uploads: `studeo/images` re-encodes the picture to WebP in the sizes of a preset (`identity.avatar.preset`; the sizes, limits and disk are in `config/images.php`), and a queued job removes the files of a replaced or deleted avatar, so a queue worker must run (the `sync` connection does it at once). A host that keeps pictures elsewhere rebinds `AvatarStorage`.
- **A shared, persistent cache store** (not `array`, not `null`), because used authenticator codes are remembered in the cache.
- **A user model that does not use soft deletes.** Deleting an account removes the user row, and the foreign keys remove everything that belongs to it.

---

## Installation

```bash
composer require studeo/identity:^0.1
php artisan identity:install
```

Fortify comes with Identity; you do not require it yourself. `identity:install` prepares the application and is safe to run again: a second run changes nothing. In this order it:

1. refuses to run in the `production` environment;
2. refuses when it finds other sign-in code, because Identity would build on top of it: Laravel Breeze, Laravel Jetstream, or an `App\Providers\FortifyServiceProvider` of your own (`--force` goes on anyway, except in production);
3. publishes Fortify's configuration when you have none, with two-factor confirmation and email verification on and `home` set to the profile screen of Identity (change `home` there to land elsewhere after a sign-in); a file you already have is never changed, and if confirmation or email verification is off in it, or `home` is still `/home`, the command prints what to set;
4. publishes the migrations of Fortify and its passkeys, and asks whether to run the migrations now (the answer is no without interaction; on a no it prints `php artisan migrate`);
5. asks which frontend to install, none being the default, and requires its package with Composer after showing you the exact command. `--frontend=none`, `--frontend=livewire` or `--frontend=inertia` answers without a question. A frontend is a package of its own, `studeo/identity-livewire` or `studeo/identity-inertia-vue`, with an install command of its own that Identity names when the require has finished.

Then finish the set-up in your application.

**1. Check the settings Identity insists on** (see the next section).

**2. Add the traits and interfaces to your user model.**

```php
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Studeo\Identity\Models\Concerns\HasProfile;
use Studeo\Identity\Models\Concerns\HasRoles;
use Studeo\Identity\Models\Concerns\ResolvesLoginIdentifier;

class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    use HasProfile, HasRoles, Notifiable, PasskeyAuthenticatable, ResolvesLoginIdentifier, TwoFactorAuthenticatable;
}
```

**3. Create the first administrator** with `php artisan identity:admin` (it asks for the name, the address and the password, and refuses to run without a terminal) or, for an unattended set-up, with `IdentityAdminSeeder` after `IdentityRolesSeeder`. The seeder reads the details from the `initial_admin` keys of the configuration.

Run `IdentityRolesSeeder` before anyone registers: it creates the role of the administrator and `identity-user`, the role that every user who registers receives. `identity-user` carries no ability; an administrator decides what it may do, and an ability mapped to it is held by every user. Until the seeder has run, a registration is refused. Set `default_role` to `null` in the configuration for a new user with no role.

Optionally publish Identity's configuration file to change the defaults:

```bash
php artisan vendor:publish --tag=identity-config
```

### Manual Installation

If you cannot run the command, do what it does. Publish Fortify's configuration, which turns two-factor confirmation on (a configuration of your own needs `Features::twoFactorAuthentication(['confirm' => true])`), then publish the migrations of Fortify and its passkeys once, and migrate:

```bash
php artisan vendor:publish --tag=fortify-config
php artisan vendor:publish --tag=fortify-migrations
php artisan migrate
```

Publish the migrations only once: every publish writes new copies with new dates. Identity's own migrations load from the package by themselves; publish them only if you want to edit them (`--tag=identity-migrations`).

---

## Settings Identity insists on

Identity checks these when it boots and refuses to start, naming the setting, rather than run with protections that would silently do nothing.

- **The session list needs the `database` session driver.** With another driver, `GET /api/identity/sessions` and `POST /api/identity/sessions/logout-others` answer that they are not implemented.
- **`fortify.guard` must be your default guard when the sessions are in the database.** The database session handler records the user of the default guard only, so a different Fortify guard would give an empty session list and leave the other sessions alive. Leave the Fortify guard as it is in a new Laravel application, or set it to the same guard as `auth.defaults.guard`.
- **`fortify.middleware` must contain `web`.** Identity adds its suspension check and its session guard to the `web` middleware group; without it a suspended user would keep a live session.
- **Two-factor authentication must have the `confirm` option on** (the installation above).

If you change one of these and a command stops with a message, the message names the setting. Package discovery, `vendor:publish` and `identity:install` boot without the `confirm` option so that the installation can finish; every other command and every web request is refused until it is set.

---

## Using Identity

- **Routes.** Fortify's own routes are replaced by Identity's, with the same methods, paths and names, so that every protected route can ask for a recent confirmation with your timeout. The `/identity` routes add the profile, username, sessions, account deletion, pending email changes and the administrator's tools. [`SPEC.md`](SPEC.md) lists every route with its request and answers. A configuration switch turns off the credential, account or administrator routes as a group, and a frontend package may do the same for itself.
- **Named routes.** Browser requests that need a sign-in page, a confirmation page, a reset form, a two-factor challenge or a verification notice redirect to the routes named `login`, `password.confirm`, `password.reset`, `two-factor.login` and `verification.notice`. Your application or an installed frontend provides them. A request that asks for JSON gets a JSON answer instead.
- **Roles and abilities.** Define your roles in a seeder that extends `RoleDefinitionsSeeder`, register your abilities with `AbilityRegistry::register`, and check roles with the `role` middleware or the `identity.has-role` ability. The owner role is never created, edited or mapped through the ordinary routes. Roles have a tier: the Owner (the one holder of the owner role) appoints Global Admins, who appoint Domain Admins; a Domain Admin has a domain (`forum`, taken from the abilities) and passes every ability of it. An actor manages a user only when the target's highest tier is strictly below their own.
- **Email changes.** A new address waits for confirmation and a cooling-off period. Schedule `php artisan identity:apply-email-changes` in your application so that a confirmed change is applied when its time comes; without a schedule it is applied at the next sign-in.
- **Actions.** Everything a route does is an Action you can call from your own code, a command or a Livewire component. [`API.md`](API.md) lists them with their calls.
- **Other packages.** A forum or a blog reads an author (public username, no email address, the address and the `srcset` of the avatar) through `UserLookupContract` and `AuthorData`, never through Identity's models. A frontend that crops the avatar before it sends it reads the size from `AvatarStorage::requirements()`.
- **Single-page applications.** A separately hosted frontend signs in through Sanctum's cookie-based flow, which the JSON routes support; the recipe is in [`SPEC.md`](SPEC.md). Identity does not issue API tokens.

---

## Documentation

- [`DESIGN.md`](DESIGN.md): the principles and the reason for each.
- [`SPEC.md`](SPEC.md): the behavioural contract: host requirements, configuration keys, routes, events, data.
- [`API.md`](API.md): the public classes and the contract for other packages.
- [`CONTRIBUTING.md`](CONTRIBUTING.md): the contribution stance and how to run the tests.
- [`CHANGELOG.md`](CHANGELOG.md): breaking and notable changes per release.

---

## Tests

The suite runs on PostgreSQL and on MySQL. [`CONTRIBUTING.md`](CONTRIBUTING.md) says how to run both.

---

## License

[MIT](LICENSE).
