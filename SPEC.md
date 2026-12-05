# Specification: Studeo\Identity

This document defines the behavioral and architectural contract of `Studeo\Identity`. It specifies host requirements, configuration parameters, public routing surfaces, data contracts, database schema, and security invariants.

---

## 1. What Identity Is and Is Not

### What Identity Is
- A headless, framework-idiomatic authentication, roles, and profile package for Laravel.
- Built on top of `laravel/fortify` and `laravel/passkeys`.
- A backend core providing JSON API and browser redirect handling for credential management, two-factor authentication (TOTP), passkeys (WebAuthn), profile attributes, username generation and reservations, role assignment, active session management, and immediate account deletion.
- A cross-package provider of author metadata via data transfer objects.

### What Identity Is Not
- **Not a UI package**: Identity core contains zero HTML templates, views, Blade components, Livewire components, Inertia pages, Vue components, stylesheets, or client-side JavaScript. Frontend interfaces are delivered as separate packages that consume this specification.
- **Not an API token service**: Personal access tokens and OAuth token issuance are deferred; stateful session cookies (via Laravel Sanctum) provide the authentication mechanism for separately hosted single-page applications.
- **Not in this release**: User listing or search, editing other users, role changes on existing users over HTTP, or any route that grants the owner role except the handover. The holder of the owner role defines roles and maps abilities through administrative write routes; user creation with roles other than the owner role is provided via administrative routes and actions; the initial administrator is created exclusively via console command or database seeder.
- **Not a permissions engine**: Identity maps abilities to roles that the consumer defines and holds no domain permissions of its own.

---

## 2. Host Requirements

To integrate `Studeo\Identity`, the host Laravel application must satisfy the following requirements:

### User Model Integration
The host application retains its authenticatable model (`App\Models\User`). Identity does not replace, subclass, or ship an alternative user model. The host model's key may be an integer, a UUID or a ULID and any other key type is refused. The passkey sign-in is a complete sign-in and does not go through the two-factor challenge.
- **Traits**: The host model must include:
  - `Studeo\Identity\Models\Concerns\HasRoles`
  - `Studeo\Identity\Models\Concerns\HasProfile`
  - `Studeo\Identity\Models\Concerns\ResolvesLoginIdentifier`
  - `Laravel\Fortify\TwoFactorAuthenticatable`
  - `Laravel\Fortify\PasskeyAuthenticatable`
- **Interfaces**: The host model must implement:
  - `Illuminate\Contracts\Auth\MustVerifyEmail`
  - `Laravel\Fortify\Contracts\PasskeyUser`
- **Deletion**: The host model must not use soft deletes. Identity deletes the user row for good and relies on foreign key cascades to remove the profile, the role pivots and the passkeys; a soft-deleted row would keep all three and the email address.
- **Login Identifier**: `ResolvesLoginIdentifier` adds an accessor `login_identifier` that returns the email address (the attribute named by `fortify.email`). Fortify reads the attribute named by `fortify.username` from the user model, among other things for the label of the authenticator entry, and Identity sets that name to `login_identifier`. An accessor wins over a column, so a host column of that name is shadowed and its value is not seen by Fortify. A user model without the accessor is refused with a `RuntimeException` at the first sign-in attempt.

### Queue Requirement
- The host application's password reset notification must be queued (implement `Illuminate\Contracts\Queue\ShouldQueue` or operate with an asynchronous queue connection). This is required to maintain constant execution timing during password reset requests, preventing address enumeration.
- Identity's own notifications (`UserInvitationNotification`, `UsernameChangedNotification`, `SignInMethodChangedNotification`, `UserSuspendedNotification`, `UserReinstatedNotification`, `UserDeletedNotification`, `EmailChangeConfirmNotification`, `EmailChangeRequestedNotification`, `EmailChangeAppliedNotification`, `EmailChangedByAdministratorNotification`) implement `ShouldQueue` directly within the package and do not rely on host configuration.

### Session Driver Requirement
- The active sessions feature (`GET /api/identity/sessions` and `POST /api/identity/sessions/logout-others`) requires the `database` session driver.
- If the application is configured with any other session driver, accessing session management endpoints renders an HTTP 501 Not Implemented response with a clear message.
- Automated session invalidation following password changes or resets operates via session password hash validation and functions on all session drivers.

### Migrations to Publish
The host application must publish and run the following database migrations:
1. **Fortify and Passkeys Migrations**: Published via `php artisan vendor:publish --tag=fortify-migrations` (publishes both Fortify's migration adding two-factor columns to the users table and the passkeys migration creating the `passkeys` table). `php artisan identity:install` does this, and asks to run the migrations.
2. **Sessions Migration**: Standard in Laravel applications; if absent, published via `php artisan session:table`.
3. **Identity Migrations**: Loaded automatically from the package, and optionally published via `php artisan vendor:publish --tag=identity-migrations`.

### Named Route Requirements for Non-JSON Requests
When non-JSON browser requests (expecting HTML redirects) are handled, the host application or an installed frontend package must register the following named routes:
- `login`: Route to the sign-in interface (redirect destination for unauthenticated guests, and for JSON requests that end a session).
- `password.confirm`: Route to the password or passkey confirmation prompt.
- `password.reset`: Route to the password reset form. Required because user invitations generate a password reset link using the password broker, allowing the invited user to choose their password through the existing password reset flow.
- `two-factor.login`: Route to the two-factor authentication challenge form.
- `verification.notice`: Route to the email verification notice prompt (for hosts enforcing email verification).

If a non-JSON request triggers authentication or confirmation middleware when these named routes are absent, the router throws `Symfony\Component\Routing\Exception\RouteNotFoundException`. The `login` route is also required for JSON requests whenever a session is ended by a password change or reset: Laravel's `AuthenticateSession` builds its redirect target before it knows the request is JSON, and without a route named `login` the answer is HTTP 500.

### Answers to a Request That Does Not Ask for JSON

The routes under `/api/identity` (account, sessions, passkey list, administrative routes and role routes) answer JSON whatever the request asks for: the first middleware of their stack makes the answer JSON, so a guest gets HTTP 401, a signed-in user whose password confirmation is missing or expired gets HTTP 423 (a request without a session gets HTTP 423 too, because the confirmation lives in the session), input that fails validation gets HTTP 422 with the errors in the body, and a signed-in user who may not use an administrative route gets HTTP 403. The routes of Fortify and Passkeys and the two signed links of an email change answer a request without `Accept: application/json` as follows. A guest is redirected to the route `login` (JSON: HTTP 401). A signed-in user whose password confirmation is missing or expired is redirected to the route `password.confirm` (JSON: HTTP 423). Input that fails validation is redirected back with the errors in the session (JSON: HTTP 422 with the errors in the body). A client that cannot follow redirects sends `Accept: application/json`.

Every throttled route answers a request that exceeds its limit with HTTP 429 and a `Retry-After` header, in both forms. A signed-in user who sends a request to a route that is only for guests (sign-in, registration, the password reset routes, the two-factor challenge and the passkey sign-in) is redirected with HTTP 302, in both forms, to the host's route named `dashboard` or `home` when it has one, and otherwise to `/`; this is the framework's default for the `guest` middleware.

### Install Command

`php artisan identity:install` prepares a host that has just required the package. In this order it: refuses in the `production` environment (failure, nothing changed, also with `--force`); refuses, naming what it found, when other sign-in code is present (the packages `laravel/breeze` or `laravel/jetstream`, or an application class `App\Providers\FortifyServiceProvider`) unless `--force` is given, which overrides only this refusal; publishes Fortify's configuration when the host has none, turning email verification on and setting `home` to the profile screen in the file it has just published (Fortify publishes the first commented out and the second as `/home`) and saying so, and never changes one that exists, printing the line `Features::twoFactorAuthentication(['confirm' => true]),` when confirmation is off, the line `Features::emailVerification(),` when email verification is off, and the path of the profile screen when `home` is still `/home`; publishes the migrations of Fortify and Passkeys unless migrations of those names are already published; and asks "Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)" (default no; without interaction the answer is no) and, on a no, prints `php artisan migrate`. Identity's own migrations load from the package and are not published. Then it chooses a frontend. The option `--frontend=none|livewire|inertia` names it; without the option a prompt offers none (the default), Livewire and Inertia with Vue, and without interaction the choice is none; any other value fails before anything is done. The packages are `studeo/identity-livewire` and `studeo/identity-inertia-vue`, with the install commands `identity-livewire:install` and `identity-inertia-vue:install`. When the package is already installed the command prints its install command and does nothing more. Otherwise it prints `composer require <package>:<constraint>`, asks "Run this command?" (default yes; only when the frontend was chosen by the prompt), runs it with the output streamed and a timeout of ten minutes, and prints the install command of the frontend, which does the rest. The constraint is `@dev` for a development version of Identity and the caret form of its major and minor for a tagged version. When Composer cannot be started the command prints what to run and ends with success; when the require fails or times out it says that nothing else was done and ends with failure; what earlier steps finished is not undone. A second run changes nothing.

### First Administrator Bootstrap
The roles seeder (`Studeo\Identity\Database\Seeders\IdentityRolesSeeder`) must run first to ensure the administrator role exists and, with the configuration that Identity ships, the default role `identity-user`; until it has run, a registration is refused. The first administrator is created by the command or the seeder; the administrator hands the role over through the route of 4.8, whose whole workflow is in 4.11; Identity creates no second administrator by any other route; a developer can still assign it in code. The initial administrator is created through one of two mechanisms:
1. **Artisan Command**: Run `php artisan identity:admin`. Refuses to run in non-interactive environments (without a terminal), outputting an error directing unattended setups to the seeder and returning failure. Checks in order: (1) returns failure if non-interactive; (2) exits successfully with an informational message without prompting if an administrator already exists; (3) uses interactive terminal prompts to collect name, email, password, and confirmation; (4) calls `CreateAdminAction`, displaying validation errors or missing role instructions on failure; (5) displays success. Accepts no password via arguments or options.
2. **Database Seeder**: Run `Studeo\Identity\Database\Seeders\IdentityAdminSeeder`. Reads initial administrator details from `config('identity.initial_admin')`. Never creates the administrator role itself. If any value is null or not a non-empty string, or an administrator already exists, it performs no action.

### Applying Email Changes
A confirmed email change applies when its `apply_after` has passed. The host schedules the command `php artisan identity:apply-email-changes` (for example every few minutes, through its own scheduler; Identity registers no schedule). The command applies every due change through `ApplyEmailChangeAction`, removes unconfirmed requests older than the confirm window (`auth.verification.expire` minutes) and applied changes older than `email_change.history_days`, prints `Applied N, removed M unconfirmed and K applied.` and returns success. It takes no argument or option. A change that is due is also applied when its user signs in, with the password (after the two-factor code when the user has one) or with a passkey, by a listener of Laravel's `Login` event, so a host without a schedule still applies a change at the next sign-in. Nothing is applied on the password step of a two-factor sign-in, and a suspended user is not applied until reinstated. A sign-in with the old address that is made before the change is due still works, and a sign-in with the old address after the change applied is refused like any unknown address.

### Web Middleware Group Configuration
Identity automatically appends `Illuminate\Session\Middleware\AuthenticateSession` to the application's `web` middleware group during package bootstrapping. This ensures that changing a password or resetting credentials invalidates all other active sessions across any session driver. Identity also appends `Studeo\Identity\Http\Middleware\EnsureUserIsNotSuspended` to the `web` group after `AuthenticateSession`. For an authenticated user who is suspended, the middleware logs the user out of the guard, invalidates the session and regenerates its token, and answers HTTP 403 with the message "Your account is suspended." It costs one query for each authenticated request. Identity appends `Studeo\Identity\Http\Middleware\EnsureAccountIsNotRestricted` to the `web` group after it. For an authenticated user whose profile has `password_change_required_at` set (a re-check at sign-in found the password breached), it answers HTTP 428 with the message "You must change your password before you continue." and the code `password_change_required` on every route except `user-password.update`, `password.confirm`, `password.confirm.store`, `password.confirmation`, `logout`, `identity.email-change.cancel` and the route named by `redirect_routes.for_password_change`; a page request is redirected to that route when it is configured. It costs one more query for each authenticated request. A new password ends the restriction. The same middleware answers HTTP 428 with the message "You must set up a second factor before you continue." and the code `two_factor_required` to an authenticated user who has no confirmed authenticator secret and no passkey, according to `require_second_factor` (a passkey counts as a second factor for this restriction, but it does not gate the password sign-in: only a confirmed authenticator secret does) (`false`: nobody; `'admins'`, the default: a holder of the owner role; `true`: everybody), on every route except `two-factor.enable`, `two-factor.confirm`, `two-factor.qr-code`, `two-factor.secret-key`, `two-factor.recovery-codes`, `two-factor.regenerate-recovery-codes`, `passkey.registration-options`, `passkey.store`, `passkey.confirm`, `passkey.confirm-options`, `password.confirm`, `password.confirm.store`, `password.confirmation`, `logout`, `identity.passkeys.index`, `identity.profile.show` and the route named by `redirect_routes.for_second_factor` (`two-factor.disable` and `passkey.destroy` are not on the list: they remove a second factor). It costs one query to read the roles for `'admins'` and one query to look for a passkey for a user without a confirmed secret. The same middleware answers HTTP 428 with the message "You must verify your email address before you continue." and the code `email_verification_required` to an authenticated user who has not verified the email address, when `require_verified_email` is true and the user model implements `Illuminate\Contracts\Auth\MustVerifyEmail` (the column alone is never read), on every route except `verification.send`, `verification.verify`, `logout`, `identity.profile.show`, `user-profile-information.update`, `password.confirm`, `password.confirm.store`, `password.confirmation`, `identity.email-change.confirm`, `identity.email-change.cancel`, `identity.email-change.destroy` and the route named by `redirect_routes.for_email_verification`. This costs no query. A user who must change the password gets the password answer first, then the second factor answer, then the email answer. The middleware runs after route model binding, so a route whose bound model does not exist (for example `passkey.destroy` with an unknown passkey id) answers 404 before any restriction; an existing passkey of another user is answered 428 like every other route. Verifying the address, or an applied email change, ends the restriction. Each list holds the page of the password confirmation (`password.confirm`) as well as its two answering routes, because the screens that a restricted account is sent to are behind the confirmation. A request that does not name its page, such as a Livewire update, is judged by the route that a frontend names for it: the frontend registers a resolver with `Identity::resolveRestrictedRouteUsing(fn (Request $request): ?string)`, and a null answer leaves the route of the request to count. Identity refuses to boot when `fortify.middleware` does not contain the group `web`, throwing `Studeo\Identity\Exceptions\FortifyMiddlewareGroupMissingException`, because the suspension check and the session guard would then run on no route of the package. While the session driver is `database`, Identity also refuses to boot when `fortify.guard` is set and differs from `auth.defaults.guard`, throwing `Studeo\Identity\Exceptions\FortifyGuardMismatchException`, because the database session handler records the user of the default guard only.

### Two-Factor Requirements
- `fortify.features` must enable two-factor authentication with the `confirm` option set to `true`. Identity refuses to boot when two-factor authentication is enabled without this option, throwing `TwoFactorConfirmationRequiredException` at startup. The one exception is a process started by `php artisan package:discover`, `php artisan vendor:publish` or `php artisan identity:install`: Composer runs the first right after the package is installed, the host runs the second to publish Fortify's configuration, and the third publishes it for the host, so none of them can wait until the option is set. The check looks at the command line of a console process only, and every other command and every web request is refused as before.
- The application's default cache store must be shared and persistent between requests (not `array`, not `null`). Replay protection of used TOTP codes is stored in the cache for the duration of the TOTP window; a non-persistent store would allow replay attacks across requests.

### Host Redirect Configuration
A user who signed in (by password, after the second factor, or by passkey), registered or verified the address goes to `config('fortify.home')`, as Fortify does. `identity:install` publishes Fortify's configuration with `home` set to the screen that `Screens::then('login', 'store')` names, the profile screen (`account.profile.edit`), because the `/home` that Fortify publishes is a page that a new Laravel application lacks; the host changes `home` in its own `config/fortify.php`. A configuration that the host already has is never changed; when its `home` is still `/home` the command prints the path of the profile screen. Identity does not overwrite this key at runtime. `config('fortify.views')` is set to `false`.

---

## 3. Configuration Keys

Package configuration is published at `config/identity.php`. The table name is `table_prefix` followed by the `tables` entry, and the entries hold the name without the prefix. All numeric limits, lengths, thresholds, and timeouts are controlled through configuration. The table lists every key of the configuration file in the order of the file, with its type and its default; it is generated from the code.

<!-- generated:config-keys -->
| Config Key | Type | Default |
| --- | --- | --- |
| `table_prefix` | `string` | `'identity_'` |
| `tables.roles` | `string` | `'roles'` |
| `tables.role_user` | `string` | `'role_user'` |
| `tables.user_profiles` | `string` | `'user_profiles'` |
| `tables.username_reservations` | `string` | `'username_reservations'` |
| `tables.role_ability` | `string` | `'role_ability'` |
| `tables.pending_email_changes` | `string` | `'pending_email_changes'` |
| `user_model` | `null` | `null` |
| `confirmation_timeout` | `int` | `900` |
| `two_factor_challenge.max_failed_codes` | `int` | `5` |
| `two_factor_challenge.lifetime_seconds` | `int` | `600` |
| `email_change.cooling_off_hours` | `int` | `24` |
| `email_change.history_days` | `int` | `90` |
| `limiters.login` | `string` | `'identity-login'` |
| `limiters.register` | `string` | `'identity-register'` |
| `limiters.password_confirm` | `string` | `'identity-password-confirm'` |
| `limiters.password_reset` | `string` | `'identity-password-reset'` |
| `limiters.password_change` | `string` | `'identity-password-change'` |
| `limiters.account_update` | `string` | `'identity-account-update'` |
| `limiters.username_change` | `string` | `'identity-username-change'` |
| `limiters.verification` | `string` | `'identity-verification'` |
| `limiters.two_factor` | `string` | `'identity-two-factor'` |
| `limiters.sensitive` | `string` | `'identity-sensitive'` |
| `limiters.passkeys` | `string` | `'identity-passkeys'` |
| `limiters.admin` | `string` | `'identity-admin'` |
| `limiters.availability` | `string` | `'identity-availability'` |
| `rate_limits.login.attempts` | `int` | `20` |
| `rate_limits.login.decay_seconds` | `int` | `60` |
| `rate_limits.register.attempts` | `int` | `5` |
| `rate_limits.register.decay_seconds` | `int` | `600` |
| `rate_limits.password_confirm.attempts` | `int` | `6` |
| `rate_limits.password_confirm.decay_seconds` | `int` | `60` |
| `rate_limits.password_reset.attempts` | `int` | `5` |
| `rate_limits.password_reset.decay_seconds` | `int` | `600` |
| `rate_limits.password_change.attempts` | `int` | `5` |
| `rate_limits.password_change.decay_seconds` | `int` | `600` |
| `rate_limits.account_update.attempts` | `int` | `10` |
| `rate_limits.account_update.decay_seconds` | `int` | `600` |
| `rate_limits.username_change.attempts` | `int` | `5` |
| `rate_limits.username_change.decay_seconds` | `int` | `600` |
| `rate_limits.verification.attempts` | `int` | `6` |
| `rate_limits.verification.decay_seconds` | `int` | `60` |
| `rate_limits.two_factor.attempts` | `int` | `5` |
| `rate_limits.two_factor.decay_seconds` | `int` | `60` |
| `rate_limits.sensitive.attempts` | `int` | `10` |
| `rate_limits.sensitive.decay_seconds` | `int` | `600` |
| `rate_limits.passkeys.attempts` | `int` | `10` |
| `rate_limits.passkeys.decay_seconds` | `int` | `60` |
| `rate_limits.admin.attempts` | `int` | `10` |
| `rate_limits.admin.decay_seconds` | `int` | `600` |
| `rate_limits.availability.attempts` | `int` | `60` |
| `rate_limits.availability.decay_seconds` | `int` | `60` |
| `routes.credentials` | `bool` | `true` |
| `routes.account` | `bool` | `true` |
| `routes.api.account` | `bool` | `true` |
| `routes.api.admin` | `bool` | `true` |
| `api.prefix` | `string` | `'api'` |
| `api.guard` | `null` | `null` |
| `redirect_routes.for_password_change` | `null` | `null` |
| `redirect_routes.for_second_factor` | `null` | `null` |
| `redirect_routes.for_email_verification` | `null` | `null` |
| `require_verified_email` | `bool` | `true` |
| `require_second_factor` | `string` | `'admins'` |
| `password.min_length` | `int` | `12` |
| `password.require_letters` | `bool` | `true` |
| `password.require_numbers` | `bool` | `true` |
| `password.require_symbols` | `bool` | `false` |
| `password.uncompromised` | `bool` | `true` |
| `password.uncompromised_threshold` | `int` | `0` |
| `password.uncompromised_timeout` | `int` | `3` |
| `username.min_length` | `int` | `8` |
| `username.max_length` | `int` | `30` |
| `username.pattern` | `string` | `'/^[a-z0-9_-]+$/'` |
| `username.reserved` | `array` | `['admin', 'administrator', 'root', 'support', 'api', 'login', 'system', 'security', 'help', 'postmaster']` |
| `username.cooldown_days` | `int` | `30` |
| `username.reservation_days` | `int` | `30` |
| `avatar.preset` | `string` | `'avatar'` |
| `owner_role` | `string` | `'admin'` |
| `default_role` | `string` | `'identity-user'` |
| `initial_admin.name` | `null` | `null` |
| `initial_admin.email` | `null` | `null` |
| `initial_admin.password` | `null` | `null` |
<!-- /generated:config-keys -->

### Meaning of the Keys
- `table_prefix`: Prefix applied to Identity tables.
- `tables.roles`: Table name for system roles.
- `tables.role_user`: Pivot table linking users and roles.
- `tables.role_ability`: Pivot table linking roles and assigned abilities.
- `tables.pending_email_changes`: Table name for requested email address changes and the history of applied ones.
- `tables.user_profiles`: Table name for user profiles and usernames.
- `tables.username_reservations`: Table name for historical username reservations.
- `user_model`: Fully-qualified class name of the host user model. Defaults to the model configured on the application's default authentication provider.
- `confirmation_timeout`: Duration in seconds during which a password or passkey confirmation remains valid for sensitive actions. Passed directly as a middleware parameter.
- `two_factor_challenge.max_failed_codes`: Number of wrong codes (a wrong code or a wrong recovery code) after which a pending two-factor sign-in ends; the user must enter the password again.
- `two_factor_challenge.lifetime_seconds`: Number of seconds a pending two-factor sign-in lasts from the password step.
- `email_change.cooling_off_hours`: Hours between the confirmation of a new email address and the moment it becomes the account address; `0` applies it at the confirmation.
- `email_change.history_days`: Days an applied email address change is kept as history (the old and the new address); the old address is personal data.
- `limiters.login`: Rate limiter name for login attempts.
- `limiters.register`: Rate limiter name for new user registration.
- `limiters.password_reset`: Rate limiter name for password reset requests.
- `limiters.password_confirm`: Rate limiter name for password confirmation submissions.
- `limiters.password_change`: Rate limiter name for authenticated password updates.
- `limiters.account_update`: Rate limiter name for account details updates (name and email).
- `limiters.username_change`: Rate limiter name for username modifications.
- `limiters.two_factor`: Rate limiter name for two-factor challenges and confirmation.
- `limiters.passkeys`: Rate limiter name for passkey authentication ceremonies.
- `limiters.sensitive`: Rate limiter name for sensitive credential and account actions (two-factor enable/disable, recovery code management, passkey deletion, device logout, account deletion).
- `limiters.admin`: Rate limiter name for administrative user creation and invitation resend.
- `limiters.verification`: Rate limiter name for email verification link requests.
- `rate_limits.<limiter>.attempts` and `rate_limits.<limiter>.decay_seconds`: Rate limiting settings (allowed attempts and decay window in seconds) for each named limiter.
- `password.min_length`: Minimum allowed character length for passwords.
- `password.require_letters`: Whether passwords must contain at least one letter.
- `password.require_numbers`: Whether passwords must contain at least one numeric digit.
- `password.require_symbols`: Whether passwords must contain at least one special symbol.
- `password.uncompromised`: Whether to check passwords against compromised data sources.
- `password.uncompromised_threshold`: Maximum allowed compromise count before rejection.
- `password.uncompromised_timeout`: Seconds to wait for the breached-password service, at registration, password change, password reset and the re-check at sign-in; a service that does not answer in time counts as unreachable.
- `username.min_length`: Minimum character length for usernames.
- `username.max_length`: Maximum character length for usernames.
- `username.pattern`: Regular expression defining permitted username characters.
- `username.reserved`: List of reserved username slugs forbidden from assignment.
- `username.cooldown_days`: Number of days a user must wait between username changes.
- `username.reservation_days`: Number of days a surrendered or deleted username remains reserved.
- `owner_role`: Role slug of the owner role, the one protected role: it is given only by the handover, and its last holder cannot be revoked or deleted. Its holder is the Owner, who ranks above every tier of section 9, "The role hierarchy". A slug is in lower case without spaces around it; a value with a capital letter or a space around it is refused with an `InvalidArgumentException` when it is used.
- `default_role`: Role slug a newly registered user receives; Identity ships `identity-user`, an ordinary role that `IdentityRolesSeeder` creates with no ability, so that every user holds a role and an administrator decides what it may do (an ability mapped to it is held by every user who registers); `null` gives a new user no role. It must not be the owner role, and an unknown slug fails registration, so the roles seeder must have run. A value with a capital letter or a space around it is refused with an `InvalidArgumentException` when it is used.
- `initial_admin`: Configuration array (`name`, `email`, `password`) used by the admin database seeder.
- `routes.credentials`: Whether the credential routes are registered (sign-in, logout, password confirmation, password reset, registration, email verification, the profile-information and password routes of Fortify, two-factor and passkeys). They are web routes.
- `routes.account`: Whether the two signed links of an email change are registered (`/identity/email-change/{change}/confirm` and `/identity/email-change/{change}/cancel`). They are web routes: a mail link opens in a browser.
- `routes.api.account`: Whether the account routes that answer JSON are registered (`/api/identity/profile`, `/api/identity/username`, `/api/identity/sessions`, `/api/identity/sessions/logout-others`, `/api/identity/account`, `/api/identity/email-change` and `/api/identity/passkeys`).
- `routes.api.admin`: Whether the administrative routes that answer JSON are registered (`/api/identity/admin/...`, `/api/identity/users/{user}/roles/{role}` and `/api/identity/assignable-roles`).
- `api.prefix`: The first segment of the path of every route that answers JSON, without slashes around it; the prefix of the host's own API routes (`api` unless the host changed it). An empty or non-string value is an `InvalidArgumentException` when the routes are registered.
- `api.guard`: The guard that authenticates the routes that answer JSON. `null` takes `fortify.guard`; a host that added Sanctum for tokens writes `sanctum`. The suspension check and the restriction check of those routes read the same guard.
- `redirect_routes.for_password_change`: The name of a route (not a URL) to which a page request (one that does not ask for JSON) of a signed-in user who must change the password is redirected; that route stays reachable for such a user. `null` answers the status page (HTTP 428). A JSON request always gets HTTP 428 with the code `password_change_required`.
- `redirect_routes.for_email_verification`: The name of a route (not a URL) to which a page request (one that does not ask for JSON) of a signed-in user who has not verified the email address is redirected; that route stays reachable for such a user. `null` answers the status page (HTTP 428). A JSON request always gets HTTP 428 with the code `email_verification_required`.
- `redirect_routes.for_second_factor`: The name of a route (not a URL) to which a page request of a signed-in user who lacks a required second factor is redirected; that route stays reachable. `null` answers the status page (HTTP 428). A JSON request always gets HTTP 428 with the code `two_factor_required`.
- `require_second_factor`: Whether a signed-in user without a second factor (a confirmed authenticator secret or a passkey) is restricted (HTTP 428) until one exists. A passkey counts as a second factor for the restriction; it does not gate the password sign-in, a confirmed authenticator secret does. `false`: nobody; `'admins'`: the Owner, every Global Admin and every Domain Admin (a holder of the owner role or of a role of tier `global_admin` or `domain_admin`); `true`: every user. Any other value throws.
- `require_verified_email`: Whether a signed-in user who has not verified the email address is restricted (HTTP 428) until the address is verified. It applies only when the user model implements `Illuminate\Contracts\Auth\MustVerifyEmail`. Must be `true` or `false`.

Switching a route group off removes only the registration of its routes. The middleware aliases, the suspension check of the signed-in user and the session guard stay registered. A frontend package switches groups off for itself with `Studeo\Identity\Identity::ignoreRoutes('credentials', 'api.admin')` in the `register` method of its provider (the names are `credentials`, `account`, `api.account` and `api.admin`); a group named there stays off whatever the configuration says. The call needs at least one group, refuses a group that does not exist with an `InvalidArgumentException`, and refuses a call that comes after Identity has registered its routes with a `LogicException`. A group that does not exist, a group that is missing and a value that is not `true` or `false` are exceptions when the routes are registered.


---

## 4. Routes and Endpoints

Identity registers all credential and profile routes directly, disabling Fortify's default route loading. Each route that belongs to a Fortify feature is registered only when the host enables that feature in `fortify.features`, and login, logout and the password confirmation routes are always registered. Every credential endpoint has a named rate limiter attached. Every confirmation-protected route enforces the configured confirmation timeout as an explicit middleware parameter.

### 4.0 Route Table

The table lists every route the package registers, with every route group and every Fortify feature switched on; the method HEAD, which the framework adds to every GET route, is not shown. It is generated from the code. The subsections that follow describe each route.

<!-- generated:routes -->
| Method | Path | Route Name |
| --- | --- | --- |
| `DELETE` | `/api/identity/account` | `identity.account.destroy` |
| `GET` | `/api/identity/admin/abilities` | `identity.admin.abilities.index` |
| `PUT` | `/api/identity/admin/roles/{role}/abilities` | `identity.admin.roles.abilities.sync` |
| `DELETE` | `/api/identity/admin/roles/{role}` | `identity.admin.roles.destroy` |
| `GET` | `/api/identity/admin/roles` | `identity.admin.roles.index` |
| `GET` | `/api/identity/admin/roles/{role}` | `identity.admin.roles.show` |
| `POST` | `/api/identity/admin/roles` | `identity.admin.roles.store` |
| `PATCH` | `/api/identity/admin/roles/{role}` | `identity.admin.roles.update` |
| `DELETE` | `/api/identity/admin/users/{user}` | `identity.admin.users.destroy` |
| `GET` | `/api/identity/admin/users/{user}/email-changes` | `identity.admin.users.email-changes.index` |
| `PUT` | `/api/identity/admin/users/{user}/email` | `identity.admin.users.email.update` |
| `GET` | `/api/identity/admin/users` | `identity.admin.users.index` |
| `POST` | `/api/identity/admin/users/{user}/invitation` | `identity.admin.users.invitation.resend` |
| `POST` | `/api/identity/admin/users/{user}/reinstatement` | `identity.admin.users.reinstate` |
| `GET` | `/api/identity/admin/users/{user}` | `identity.admin.users.show` |
| `POST` | `/api/identity/admin/users` | `identity.admin.users.store` |
| `POST` | `/api/identity/admin/users/{user}/suspension` | `identity.admin.users.suspend` |
| `GET` | `/api/identity/assignable-roles` | `identity.assignable-roles.index` |
| `GET` | `/identity/email-change/{change}/cancel` | `identity.email-change.cancel` |
| `GET` | `/identity/email-change/{change}/confirm` | `identity.email-change.confirm` |
| `DELETE` | `/api/identity/email-change` | `identity.email-change.destroy` |
| `POST` | `/api/identity/owner/handover` | `identity.owner.handover` |
| `GET` | `/api/identity/passkeys` | `identity.passkeys.index` |
| `DELETE` | `/api/identity/profile/avatar` | `identity.profile.avatar.destroy` |
| `POST` | `/api/identity/profile/avatar` | `identity.profile.avatar.update` |
| `GET` | `/api/identity/profile` | `identity.profile.show` |
| `PATCH` | `/api/identity/profile` | `identity.profile.update` |
| `POST` | `/api/identity/sessions/logout-others` | `identity.sessions.destroy-others` |
| `GET` | `/api/identity/sessions` | `identity.sessions.index` |
| `PUT` | `/api/identity/username` | `identity.username.update` |
| `PUT` | `/api/identity/users/{user}/roles/{role}` | `identity.users.roles.assign` |
| `DELETE` | `/api/identity/users/{user}/roles/{role}` | `identity.users.roles.revoke` |
| `POST` | `/login` | `login.store` |
| `POST` | `/logout` | `logout` |
| `POST` | `/passkeys/confirm` | `passkey.confirm` |
| `GET` | `/passkeys/confirm/options` | `passkey.confirm-options` |
| `DELETE` | `/user/passkeys/{passkey}` | `passkey.destroy` |
| `POST` | `/passkeys/login` | `passkey.login` |
| `GET` | `/passkeys/login/options` | `passkey.login-options` |
| `GET` | `/user/passkeys/options` | `passkey.registration-options` |
| `POST` | `/user/passkeys` | `passkey.store` |
| `POST` | `/user/confirm-password` | `password.confirm.store` |
| `GET` | `/user/confirmed-password-status` | `password.confirmation` |
| `POST` | `/forgot-password` | `password.email` |
| `POST` | `/reset-password` | `password.update` |
| `POST` | `/register` | `register.store` |
| `POST` | `/user/confirmed-two-factor-authentication` | `two-factor.confirm` |
| `DELETE` | `/user/two-factor-authentication` | `two-factor.disable` |
| `POST` | `/user/two-factor-authentication` | `two-factor.enable` |
| `POST` | `/two-factor-challenge` | `two-factor.login.store` |
| `GET` | `/user/two-factor-qr-code` | `two-factor.qr-code` |
| `GET` | `/user/two-factor-recovery-codes` | `two-factor.recovery-codes` |
| `POST` | `/user/two-factor-recovery-codes` | `two-factor.regenerate-recovery-codes` |
| `GET` | `/user/two-factor-secret-key` | `two-factor.secret-key` |
| `PUT` | `/user/password` | `user-password.update` |
| `PUT` | `/user/profile-information` | `user-profile-information.update` |
| `POST` | `/email/verification-notification` | `verification.send` |
| `GET` | `/email/verify/{id}/{hash}` | `verification.verify` |
<!-- /generated:routes -->

### 4.1 Authentication and Registration Routes

#### `POST /login`
- **Route Name**: `login.store`
- **Middleware**: `web`, `guest:web`, `throttle:<login-limiter>`
- **Request Fields**:
  - `login_identifier` (`string`, required): User email address or username. The name is the value of `fortify.username`, which Identity sets. A request that sends only `login` is refused with HTTP 422 under `login_identifier`.
  - `password` (`string`, required): User password.
  - `remember` (`bool`, optional): Whether to persist session across browser restarts.
- **JSON Result**:
  - Without 2FA: HTTP 200 `{"two_factor": false}`.
  - With 2FA: HTTP 200 `{"two_factor": true}`.
- **Redirect Result**:
  - Without 2FA: Redirect to intended destination or `fortify.home` (see "Host Redirect Configuration").
  - With 2FA: Redirect to named route `two-factor.login`.
- **Failure Responses**:
  - HTTP 422: Validation error or credentials mismatch (identical message for unknown user or wrong password).
  - HTTP 422: Account suspended. Returns the message "Your account is suspended." under `login_identifier`, given only when the credentials prove who the user is (also when two-factor authentication is enabled, before any challenge); a wrong password or unknown login retain the uniform credentials mismatch response.
  - HTTP 429: Too many requests (rate limit exceeded, dispatches `Lockout`).

#### `POST /logout`
- **Route Name**: `logout`
- **Middleware**: `web`, `auth:web`
- **Request Fields**: None.
- **JSON Result**: HTTP 204 (empty body).
- **Redirect Result**: Redirect to the host application's configured destination (`Fortify::redirects('logout', ...)` / host's `fortify.home`).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.

#### `POST /register`
- **Route Name**: `register.store`
- **Middleware**: `web`, `guest:web`, `throttle:<register-limiter>`
- **Request Fields**:
  - `name` (`string`, required, max length).
  - `email` (`string`, required, email, max length).
  - `password` (`string`, required, confirmed, conforming to password rules).
- **JSON Result**: HTTP 201 with the JSON body `""` (Fortify's register response: an empty JSON string).
- **Redirect Result**: Redirect to intended destination or `fortify.home` (see "Host Redirect Configuration").
- **Failure Responses**:
  - HTTP 422: Validation error (invalid email, duplicate email, password complexity failure). Note: Registration reveals whether an email is already registered via uniqueness validation.
  - HTTP 429: Too many requests.

### 4.2 Password Recovery Routes

#### `POST /forgot-password`
- **Route Name**: `password.email`
- **Middleware**: `web`, `guest:web`, `throttle:<password-reset-limiter>`, `identity.refuse-suspended-reset:link`
- **Request Fields**:
  - `email` (`string`, required, email).
- **JSON Result**: HTTP 200 `{"message": "<translated passwords.sent message>"}`.
- **Redirect Result**: Redirect back with session status.
- **Behavior**: Returns identical HTTP 200 success response whether the email exists, does not exist, or has recently requested a reset link, preventing account enumeration. A suspended user's address gets the same response, after the same minimum time, and no mail is sent.
- **Failure Responses**:
  - HTTP 422: Malformed email syntax.
  - HTTP 429: Too many requests.

#### `POST /reset-password`
- **Route Name**: `password.update`
- **Middleware**: `web`, `guest:web`, `throttle:<password-reset-limiter>`, `identity.refuse-suspended-reset:complete`
- **Request Fields**:
  - `token` (`string`, required).
  - `email` (`string`, required, email).
  - `password` (`string`, required, confirmed, conforming to password rules).
  - `remove_passkeys` (`boolean`, optional, default false): when true, every passkey of the user is deleted together with the password change.
- **JSON Result**: HTTP 200 `{"message": "<translated passwords.reset message>"}`.
- **Redirect Result**: Redirect to `fortify.redirects.password-reset` when the host sets it, otherwise to the sign-in screen, with the translated `passwords.reset` message under the session key `status`. (Identity sets `fortify.views` to `false`, and without views Fortify sends the user to `fortify.home`; so Identity writes `Screens::path('login')` into `fortify.redirects.password-reset` while that key is empty.)
- **Behavior**: An unknown email address is rejected with the invalid token error under `email`, preventing account enumeration. A suspended user is rejected with the same error even when the token is valid, and the password is not changed. A reset token requested before a suspension is deleted by the suspension, so it is an invalid token also after the reinstatement. `remove_passkeys` is read only after the token was accepted and the user is not suspended; a value that Laravel's `boolean` rule refuses (anything but `true`, `false`, `1`, `0`, `"1"` and `"0"`) is HTTP 422 under `remove_passkeys` and nothing is changed, and so is a refused password. The passkeys are deleted with the action of `laravel/passkeys` in the same database transaction as the new password, so each deletion queues a `SignInMethodChangedNotification` to the user. The reset removes passkeys only: the authenticator secret and the recovery codes stay, and the reset does not sign the user in. A user who then has no second factor and is required to have one (`require_second_factor`) is answered HTTP 428 with the code `two_factor_required` at the next request after signing in. The option exists because a reset does not end a passkey that an attacker planted while signed in. The reset also discards the open email change of the user, confirmed or not, in the same transaction as the new password, and dispatches `EmailChangeCancelled` after the commit; the history of applied changes stays. A refused password or a refused field discards nothing. The reason is the same: a change that an attacker confirmed from their own mailbox must not outlive the recovery.
- **Failure Responses**:
  - HTTP 422: Password rules failure, a `remove_passkeys` value that is not a boolean, or invalid token/user.
  - HTTP 429: Too many requests.

### 4.3 Email Verification Routes

#### `GET /email/verify/{id}/{hash}`
- **Route Name**: `verification.verify`
- **Middleware**: `web`, `auth:web`, `signed`, `throttle:<verification-limiter>`
- **Request Fields**: None (route parameters).
- **JSON Result**: HTTP 204 (empty body).
- **Redirect Result**: Redirect to `fortify.home` with the verified parameter (see "Host Redirect Configuration").
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Invalid or expired signature.
  - HTTP 429: Too many requests.

#### `POST /email/verification-notification`
- **Route Name**: `verification.send`
- **Middleware**: `web`, `auth:web`, `throttle:<verification-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 202 (empty body).
- **Redirect Result**: Redirect back with status.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 429: Too many requests.

### 4.4 Password and Profile Management Routes

#### `GET /user/confirmed-password-status`
- **Route Name**: `password.confirmation`
- **Middleware**: `web`, `auth:web`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 `{"confirmed": true}` or `{"confirmed": false}`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.

#### `POST /user/confirm-password`
- **Route Name**: `password.confirm.store`
- **Middleware**: `web`, `auth:web`, `throttle:<password-confirm-limiter>`
- **Request Fields**:
  - `password` (`string`, required).
- **JSON Result**: HTTP 201 (empty body).
- **Redirect Result**: Redirect to intended destination.
- **Behavior**: The password is checked against the signed-in user's own account, found by the user key, whatever `fortify.username` says. A successful confirmation stores `auth.password_confirmed_at` in the session.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: Incorrect password (non-JSON: redirect back with the error under `password`).
  - HTTP 429: Too many requests.

#### `PUT /user/password`
- **Route Name**: `user-password.update`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<password-change-limiter>`
- **Request Fields**:
  - `current_password` (`string`, required).
  - `password` (`string`, required, confirmed, conforming to password rules).
- **JSON Result**: HTTP 200 (empty body).
- **Redirect Result**: Redirect back with `status = 'password-updated'`.
- **Behavior**: Automatically invalidates all other active sessions across any session driver via password hash verification. The open email change of the user, confirmed or not, is discarded in the same transaction as the new password, and `EmailChangeCancelled` is dispatched after the commit; the history of applied changes stays. A wrong current password or a refused new password discards nothing.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: Incorrect current password or password complexity failure.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `PUT /user/profile-information`
- **Route Name**: `user-profile-information.update`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<account-update-limiter>`
- **Request Fields**:
  - `name` (`string`, sometimes, required, max length).
  - `email` (`string`, sometimes, required, email, max length, unique).
- **JSON Result**: HTTP 200 (empty body).
- **Redirect Result**: Redirect back with `status = 'profile-information-updated'`.
- **Behavior**: The name is written at once. A changed email address (trimmed, lower case, unique among users) is not written: the Action creates a pending email change for the signed-in user, replacing an earlier pending one of the user (applied changes, the history, stay), sends a queued mail with a signed confirm link to the new address and a queued notice with a signed cancel link to the old address, and dispatches `EmailChangeRequested`. The account address, the verification state and the sessions stay as they are until the change applies. The confirm link ends after `auth.verification.expire` minutes; the cancel link ends after that window plus `email_change.cooling_off_hours` plus 24 hours. The route runs under the `account_update` limiter, so one user can have at most the limit's number of requests mailed to arbitrary addresses in its window. The links are signed routes `identity.email-change.confirm` and `identity.email-change.cancel`, and a host that switches the `account` route group off registers routes with these names itself. The change applies through the command described in 'Applying Email Changes' or at the next sign-in of the user once its cooling-off period has ended.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: Validation error or duplicate email.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

### 4.5 Two-Factor Authentication Routes

#### `POST /two-factor-challenge`
- **Route Name**: `two-factor.login.store`
- **Middleware**: `web`, `guest:web`, `throttle:<two-factor-limiter>`, `identity.pending-login`
- **Request Fields**:
  - `code` (`?string`): Standard TOTP authentication code.
  - `recovery_code` (`?string`): One-time recovery code.
- **JSON Result**: HTTP 204 (empty body).
- **Redirect Result**: Redirect to intended destination or host configured home.
- **Failure Responses**:
  - HTTP 422: Invalid or previously used code, or no pending sign-in. A pending sign-in ends, and the answer is the same as for no pending sign-in, after the configured number of wrong codes, after the configured lifetime, and when the user was suspended after the password step; the code is then not checked and a recovery code is not used up.
  - HTTP 429: Too many requests.

#### `POST /user/two-factor-authentication`
- **Route Name**: `two-factor.enable`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**:
  - `force` (`?bool`): When `true`, replaces the secret and recovery codes — honoured only while the secret is unconfirmed. Once the secret is confirmed, the `force` field is ignored and a repeated enable call changes nothing.
- **JSON Result**: HTTP 200 (empty body).
- **Redirect Result**: Redirect back with `status = 'two-factor-authentication-enabled'`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `POST /user/confirmed-two-factor-authentication`
- **Route Name**: `two-factor.confirm`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<two-factor-limiter>`
- **Request Fields**:
  - `code` (`string`, required): Standard TOTP code.
- **JSON Result**: HTTP 200 (empty body).
- **Redirect Result**: Redirect back with `status = 'two-factor-authentication-confirmed'`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: Invalid or expired code (non-JSON: redirect back with the error `code` in the error bag `confirmTwoFactorAuthentication`, not in the default bag).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `DELETE /user/two-factor-authentication`
- **Route Name**: `two-factor.disable`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 (empty body).
- **Redirect Result**: Redirect back with `status = 'two-factor-authentication-disabled'`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /user/two-factor-qr-code`
- **Route Name**: `two-factor.qr-code`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 `{"svg": "<svg>...</svg>", "url": "otpauth://..."}` while the secret is not confirmed; HTTP 200 with an empty list when the account has no secret or the secret is confirmed (the code is not given again after the confirmation).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /user/two-factor-secret-key`
- **Route Name**: `two-factor.secret-key`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 `{"secretKey": "<unencrypted-secret>"}` while the secret is not confirmed.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 404: The account has no secret (`Two factor authentication has not been enabled.`), or the secret is confirmed (`The secret key is not shown again once two-factor authentication is confirmed.`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /user/two-factor-recovery-codes`
- **Route Name**: `two-factor.recovery-codes`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 array of recovery code strings.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `POST /user/two-factor-recovery-codes`
- **Route Name**: `two-factor.regenerate-recovery-codes`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 (empty body).
- **Redirect Result**: Redirect back with `status = 'recovery-codes-generated'`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

### 4.6 Passkey Routes

#### `GET /passkeys/login/options`
- **Route Name**: `passkey.login-options`
- **Middleware**: `web`, `guest:web`, `throttle:<passkeys-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 WebAuthn public key credential request options.
- **Failure Responses**:
  - HTTP 429: Too many requests.

#### `POST /passkeys/login`
- **Route Name**: `passkey.login`
- **Middleware**: `web`, `guest:web`, `throttle:<passkeys-limiter>`
- **Request Fields**:
  - `credential` (`array`, required): WebAuthn assertion payload.
- **JSON Result**: HTTP 200 `{"redirect": "<target-url>"}`.
- **Redirect Result**: Redirect to intended destination or host configured home.
- **Failure Responses**:
  - HTTP 422: WebAuthn verification failure.
  - HTTP 422: Account suspended. Returns the message "Your account is suspended." under `credential`, given only when the passkey credentials prove who the user is.
  - HTTP 429: Too many requests.

#### `GET /passkeys/confirm/options`
- **Route Name**: `passkey.confirm-options`
- **Middleware**: `web`, `auth:web`, `throttle:<passkeys-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 WebAuthn confirmation options for authenticated user.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 429: Too many requests.

#### `POST /passkeys/confirm`
- **Route Name**: `passkey.confirm`
- **Middleware**: `web`, `auth:web`, `throttle:<passkeys-limiter>`
- **Request Fields**:
  - `credential` (`array`, required): WebAuthn confirmation assertion payload.
- **JSON Result**: HTTP 200 `{"redirect": "<target-url>"}`.
- **Redirect Result**: Redirect to intended destination.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: WebAuthn verification failure.
  - HTTP 429: Too many requests.

#### `GET /user/passkeys/options`
- **Route Name**: `passkey.registration-options`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<passkeys-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 WebAuthn credential creation options.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `POST /user/passkeys`
- **Route Name**: `passkey.store`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<passkeys-limiter>`
- **Request Fields**:
  - `name` (`string`, required): Friendly name for the passkey.
  - `credential` (`array`, required): WebAuthn attestation payload.
- **JSON Result**: HTTP 200 `{"status": "passkey-registered", "id": "<id>", "name": "<name>"}`.
- **Redirect Result**: Redirect back with `status = 'passkey-registered'`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: WebAuthn attestation verification failure.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `DELETE /user/passkeys/{passkey}`
- **Route Name**: `passkey.destroy`
- **Middleware**: `web`, `auth:web`, `password.confirm:,<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 `{"status": "passkey-deleted"}`.
- **Redirect Result**: Redirect back with `status = 'passkey-deleted'`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Passkey does not belong to the authenticated user.
  - HTTP 404: Passkey not found.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

### 4.7 Identity Profile and Account Routes

#### `GET /api/identity/profile`
- **Route Name**: `identity.profile.show`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `throttle:<identity.limiters.account_update>`
- **Request Fields**: None.
- **JSON Result**: HTTP 200 `UserData` representation containing `id`, `name`, `username`, `email`, `email_verified`, `two_factor_enabled`, `has_passkeys`, `roles`, `bio`, `phone`, `avatar`, `avatar_srcset`, `timezone` and `pending_email`. `avatar` is the address of the picture to show (the value of the profile column `avatar` that `AvatarStorage::present` turns into an address), and `avatar_srcset` is the `srcset` of an uploaded picture (null for a value that is an address already). `pending_email` is `null` when the user has no open email change; otherwise an object with `address` (the new address), `confirmed` (whether the new address has been confirmed) and `applies_at` (ISO 8601 time at which the change applies, `null` until it is confirmed). The answer is the account state of the signed-in user and of nobody else.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 404: Not Found (the user has no profile row).
  - HTTP 429: Too many requests.

#### `PATCH /api/identity/profile`
- **Route Name**: `identity.profile.update`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `throttle:<identity.limiters.account_update>`
- **Request Fields**:
  - `bio` (`?string`, nullable, maximum 1000 characters).
  - `phone` (`?string`, nullable, maximum 30 characters; digits, spaces, parentheses, dots, hyphens and an optional leading plus).
  - `timezone` (`?string`, nullable, valid timezone identifier, maximum 100 characters).
- **Behavior**: Calls `UpdateProfileAction`. The validation rules are enforced by the Action, so that every caller gets them. Keys present in the request body with a `null` value clear the corresponding profile field. Keys absent from the request body leave the existing profile field unchanged. Foreign fields (`name`, `email`, `username`, `roles`) submitted in the request body are ignored, and so is the avatar (`avatar` or `avatar_url`): the picture is not a field of the profile and changes only through the routes of the avatar. If no profile row exists for the user, one is allocated first via `UserProfileAllocator`. If any field value changes, the profile row is updated under `lockForUpdate()`, and `UserProfileUpdated` is dispatched after commit. If nothing changes or all fields are absent, no event is dispatched and no profile write occurs.
- **JSON Result**: HTTP 204 (No Content).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user cannot update another user's profile; suspended user).
  - HTTP 422: Validation error (invalid URL, non-https scheme, invalid phone format, invalid timezone identifier, or length exceeded).
  - HTTP 429: Too many requests (governed by `identity.limiters.account_update`).

#### `POST /api/identity/profile/avatar`
- **Route Name**: `identity.profile.avatar.update`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `throttle:<identity.limiters.account_update>`
- **Request Fields**: `multipart/form-data` with `avatar` (a file, required). The form request checks only that a file was sent.
- **Behavior**: Calls `UpdateAvatarAction`. The picture is judged and re-encoded by the bound `AvatarStorage` (6.14): with the default store, `studeo/images` checks the type, the bytes and the pixels against the preset named by `identity.avatar.preset`, re-encodes the picture to WebP in the sizes of the preset and drops the metadata. The size is never taken from the request. The profile keeps the one string that the store returns. The picture that is replaced is removed by a queued job after the change has committed; a change that fails removes the new files the same way. Dispatches `UserProfileUpdated` with the changed field `avatar`. Requires no password confirmation, like the other profile fields.
- **JSON Result**: HTTP 204 (No Content).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 422: Validation error under `avatar` (no file was sent, or the picture was refused: not a picture that can be read, a kind that is not accepted, too many bytes, too many pixels).
  - HTTP 429: Too many requests (governed by `identity.limiters.account_update`).

#### `DELETE /api/identity/profile/avatar`
- **Route Name**: `identity.profile.avatar.destroy`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `throttle:<identity.limiters.account_update>`
- **Request Fields**: None.
- **Behavior**: Calls `RemoveAvatarAction`. Clears the avatar, whether it is an uploaded picture or an https address, queues the removal of the files of an uploaded picture and dispatches `UserProfileUpdated` with the changed field `avatar`. Answers 204 and changes nothing when there is no avatar.
- **JSON Result**: HTTP 204 (No Content).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 429: Too many requests.

#### `PUT /api/identity/username`
- **Route Name**: `identity.username.update`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<identity.limiters.username_change>`
- **Request Fields**:
  - `username` (`string`, required).
- **JSON Result**: HTTP 200 `{"username": "<stored username>"}`.
- **Behavior**: Dispatches `UsernameChanged`. Sends a security notification to the primary email. Surrendered username is placed into reservations. Reclaiming one's own reserved username is permitted if the reservation has not expired. Cooldown period is enforced between changes.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 422: Validation error (not a string or missing; a malformed or reserved username; inside the cooldown; taken or reserved by another user).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /api/identity/passkeys`
- **Route Name**: `identity.passkeys.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`
- **Feature Gate**: Registered only while Fortify's `passkeys` feature is enabled.
- **Request Fields**: None.
- **Behavior**: Returns passkeys belonging to the authenticated user ordered by creation time (`created_at` ascending, then `id`). Exposes no credential material (`credential_id`, `credential`, and `authenticator` are strictly excluded).
- **JSON Result**: HTTP 200 array of `PasskeyData` objects containing `id`, `name`, `created_at`, and `last_used_at`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.

#### `GET /api/identity/sessions`
- **Route Name**: `identity.sessions.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `throttle:<identity.limiters.account_update>`
- **Request Fields**: None.
- **Requires**: `database` session driver.
- **Behavior**: Returns the active sessions of the signed-in user and of nobody else, newest activity first, at most one hundred. The `id` is a SHA-256 hash of the session identifier, never the identifier itself, and is stable between requests. `is_current_device` is true for the session of the request. `label` is a readable name of the device made from the user agent, such as "Chrome on macOS" or "Safari on iPhone"; it is "Unknown device" when the user agent names neither a browser nor a system. The names of browsers and systems are not translated; the word "on" and the text "Unknown device" go through Laravel's translator as JSON keys (`:browser on :platform` and `Unknown device`), so a host translates them in its own language file. The raw `user_agent` stays in the result.
- **JSON Result**: HTTP 200 array of active sessions (`id`, `ip_address`, `user_agent`, `label`, `last_activity`, `is_current_device`).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 429: Too many requests.
  - HTTP 501: Not Implemented (the session driver is not `database`, with the message of `UnsupportedSessionDriverException`).

#### `POST /api/identity/sessions/logout-others`
- **Route Name**: `identity.sessions.destroy-others`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **Requires**: `database` session driver.
- **Behavior**: Ends every session of the signed-in user except the session of the request, clears the remember-me token (so the current device also loses remember-me and signs in again when its session ends), and dispatches `OtherDevicesLoggedOut`.
- **JSON Result**: HTTP 204 (No Content).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.
  - HTTP 501: Not Implemented (the session driver is not `database`, with the message of `UnsupportedSessionDriverException`).

#### `DELETE /api/identity/account`
- **Route Name**: `identity.account.destroy`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **Behavior**: Calls `DeleteAccountAction`, authorised by `identity.update-profile`, so that only the signed-in user can delete their own account. Immediate deletion (no grace period), in one database transaction: it refuses the deletion when the user is the last remaining holder of the owner role (row-level lock with `lockForUpdate`), dispatches the cancelable `DeletingAccount` event (a listener may veto), reserves the username in `identity_username_reservations` for `username.reservation_days`, ends the sessions when the `database` session driver is configured, deletes the password reset token of the user (skipped when the token table does not exist), and deletes the host user model; the profile, the role pivots and the passkeys are removed by foreign key cascades. After the commit it dispatches `UserDeleted` (the user is the actor and there is no reason) and queues `UserDeletedNotification` in its own-deletion form to the address read before the deletion. The route then signs the guard out, invalidates the session and regenerates the CSRF token.
- **JSON Result**: HTTP 204 (No Content).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 422: Validation error under `user`: the user is the only holder of the owner role (`LastOwnerException`), or a listener of `DeletingAccount` vetoed the deletion (`AccountDeletionVetoedException`; the message is the listener's reason). Nothing is deleted and the session stays.
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /identity/email-change/{change}/confirm`
- **Route Name**: `identity.email-change.confirm`
- **Middleware**: `web`, `auth:web`, `signed`, `throttle:<verification-limiter>`
- **Request Fields**: None (route parameter `change`, digits only; any other value is HTTP 404).
- **Behavior**: Calls `ConfirmEmailChangeAction`, authorised by `identity.update-account-details`, so that only the signed-in owner of the pending change can confirm it; sets `confirmed_at` and sets `apply_after` to `email_change.cooling_off_hours` hours after the confirmation; a change that is already confirmed keeps its first values; the account address changes only when the change applies, which the Action `ApplyEmailChangeAction` does at once when `email_change.cooling_off_hours` is 0 and otherwise when the period has ended; it applies only a confirmed change whose `apply_after` has passed and whose user is not suspended; it sets the account address and `email_verified_at`, marks the row `applied_at` (the row stays as history), ends no session and touches no token; it checks again that no other user has the address, and if one has, it deletes the pending change and dispatches `EmailChangeCancelled`; after a successful apply it sends a queued `EmailChangeAppliedNotification` to the old and to the new address and dispatches `EmailChangeApplied`; the route needs no password confirmation because the signed link sent to the new address is its proof, as for `verification.verify`.
- **JSON Result**: HTTP 204.
- **Redirect Result**: Redirect to the host application's configured destination (`fortify.home`).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user, or invalid or expired signature).
  - HTTP 404: Not Found (no pending change with this id for the signed-in user).
  - HTTP 429: Too many requests.

#### `DELETE /api/identity/email-change`
- **Route Name**: `identity.email-change.destroy`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**: None.
- **Behavior**: Calls `DiscardEmailChangeAction`, authorised by `identity.update-account-details`; deletes the pending change of the signed-in user (applied rows, the history, stay), ends every session of the user except the session of the request when the `database` session driver is configured (with another driver the sessions are not touched), clears the remember-me token, and dispatches `EmailChangeCancelled`.
- **JSON Result**: HTTP 204.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (suspended user).
  - HTTP 404: Not Found (nothing is pending).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /identity/email-change/{change}/cancel`
- **Route Name**: `identity.email-change.cancel`
- **Middleware**: `web`, `signed`, `throttle:<verification-limiter>` (no authentication and no password confirmation: the signed link mailed to the old address is the proof, and opening it without a session is the purpose).
- **Request Fields**: None (route parameter `change`, digits only; any other value is HTTP 404).
- **Behavior**: Calls `CancelEmailChangeAction`, a public Action without an actor, in one transaction deletes the pending change, ends every session of the user when the `database` session driver is configured (with another driver the sessions are not touched), clears the remember-me token and deletes the password reset token of the user; after the commit dispatches `EmailChangeCancelled` and sends a password reset link to the old address when Fortify's reset passwords feature is enabled, except for a suspended user, who gets no mail; a link works once: after the change is gone it answers 404; a mail scanner that opens the link cancels the change.
- **JSON Result**: HTTP 204.
- **Redirect Result**: Redirect to the host application's configured destination (`fortify.home`).
- **Failure Responses**:
  - HTTP 403: Invalid or expired signature.
  - HTTP 404: Not Found (no pending change with this id).
  - HTTP 429: Too many requests.

### 4.8 Administrative User Management Routes

Identity provides administrative endpoints for inviting new users and handing over the global administrator. These routes apply middleware: `web`, `auth:web`, `identity.admin` (ensures the user is the Owner or a Global Admin: `identity.manage-roles`; the handover route, the one route named `identity.owner.*`, has `identity.owner` instead, which admits the Owner only), `password.confirm:,<identity.confirmation_timeout>`, and `throttle:<admin-limiter>`.

#### `GET /api/identity/admin/users`
- **Route Name**: `identity.admin.users.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `throttle:<admin-limiter>` (a read route: no password confirmation)
- **Query Parameters** (all optional; an empty value counts as absent; any other parameter is refused under its own name):
  - `page` (`integer`, from 1 to 1,000,000, default 1; a larger value is refused, not reduced).
  - `per_page` (`integer`, from 1 to 100, default 25; a larger value is refused, not reduced).
  - `sort` (`name`, `username`, `email` or `created_at`, with a leading `-` for the descending order; default `name`; the user key breaks ties, so that a page never repeats or skips a row).
  - `status` (`active` or `suspended`).
  - `invitation` (`none`, `pending` or `accepted`).
  - `role` (a role slug, trimmed and lower-cased; an unknown slug is refused).
  - `q` (2 to 100 characters; matches a part of the name, the address or the username without regard to case; `%` and `_` are plain characters).
- **Behavior**: Calls `ListUsersAction`. Lists the users of the configured user model, joined to their profiles: a user with no profile row is listed as active, with no invitation and no username. The roles of the page are loaded in one query and the policy checks behind `can` ask the database nothing more. No user key, column or table comes from the request.
- **JSON Result**: HTTP 200 with three keys. `data` is an array of `AdminUserListItemData` objects. `meta` holds `current_page`, `per_page`, `total`, `last_page` and `sort` (the order asked for). `links` holds `first`, `last`, `prev` and `next`: absolute URLs of the route that keep the filters, the order and the page size, `null` where there is no such page.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 422: Validation error under the parameter (a value that is not accepted, or a parameter the list does not have); with a redirect back carrying the errors when JSON is not asked for.
  - HTTP 429: Too many requests.

#### `GET /api/identity/admin/users/{user}`
- **Route Name**: `identity.admin.users.show`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `throttle:<admin-limiter>` (a read route: no password confirmation)
- **Request Fields**: None.
- **Behavior**: Calls `ShowUserAction`. Validates that `{user}` is a well-formed key and finds the target user model, otherwise returning HTTP 404. Authorizes `identity.manage-roles`. Describes the user exactly as a row of the list does (the same `DescribeUserAction`), so that a screen for one user needs no search of the list: a user with no profile row is shown as active, with no invitation and no username.
- **JSON Result**: HTTP 200 with one key, `data`, an `AdminUserListItemData` object.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 429: Too many requests.

#### `POST /api/identity/admin/users`
- **Route Name**: `identity.admin.users.store`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `name` (`string`, required, max length).
  - `email` (`string`, required, email, max length).
  - `roles` (`array`, optional): Array of role slugs to assign to the new user.
- **Behavior**: Calls `CreateUserAction`. Normalizes email (`trim(strtolower($email))`). Generates a random username and an unusable random password. Forbids assigning the owner role (`config('identity.owner_role')`) or an unknown role slug, returning HTTP 422 with a single uniform error message under `roles` (`"The selected roles are invalid."`). Refuses with HTTP 403 a role that the actor may not give (`Role::assignableBy`: a Global Admin gives roles of tier `domain_admin` and `ordinary`, the Owner every role but the owner role). Rejects duplicate email addresses with HTTP 422 under `email`. Sets `invited_at` timestamp on user profile. Sends `UserInvitationNotification` containing a password reset link to the host's `password.reset` route with token and email. Dispatches `UserInvited` event. When Fortify's reset passwords feature is disabled, returns HTTP 501 with the message of `InvitationsUnavailableException`. When the invited user resets their password using the invitation link, a listener sets `invitation_accepted_at` and automatically marks the user's email as verified (if not already verified), because following the mailed link proves control of the mailbox.
- **JSON Result**: HTTP 201 `AdminUserData` object: `id`, `name`, `username`, `email`, `roles`, `invitation_status` (`'pending'`).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 422: Validation error (duplicate email under `email`, or unknown role slug or the owner role under `roles`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.
  - HTTP 501: Not Implemented (when Fortify reset passwords feature is disabled).

#### `POST /api/identity/admin/users/{user}/invitation`
- **Route Name**: `identity.admin.users.invitation.resend`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**: None (route parameter `{user}`).
- **Behavior**: Resends invitation. A `{user}` parameter that is not a valid key for the configured user model or does not exist returns HTTP 404. A suspended user is refused with HTTP 422 under `user` and no mail is sent. Permitted only while invitation is pending (`invited_at` is set and `invitation_accepted_at` is null); otherwise returns HTTP 422 with an error message under `invitation`. Generates a new password broker reset token, dispatches `UserInvitationNotification`, updates `invited_at` timestamp, and dispatches `UserInvited` (marked as resend). Token validity duration matches the password broker's configured expiration. When Fortify's reset passwords feature is disabled, returns HTTP 501 with the message of `InvitationsUnavailableException`. When the user accepts the resent invitation via password reset, the listener sets `invitation_accepted_at` and marks their email as verified.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 422: Invitation is not pending (already accepted or user was not invited), or the user is suspended (message under `user`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.
  - HTTP 501: Not Implemented (when Fortify reset passwords feature is disabled).

#### `POST /api/identity/owner/handover`
- **Route Name**: `identity.owner.handover`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.owner`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `user` (`string`, required): Identifier of the target user.
- **Behavior**: Calls `HandOverAdministratorAction`. Validates that `user` is a well-formed key and finds the target user model, otherwise returning HTTP 422 with `"The selected user is invalid."` under `user`. Locks the administrator role row (`lockForUpdate()`), authorizes the actor (`identity.manage-roles`), verifies the target is not the actor (`"You already hold the administrator role."`), does not already hold the administrator role (`"The user already holds the administrator role."`), has a verified email address (`"The user has not verified their email address."`), and is not suspended (`"The user is suspended."`), throwing HTTP 422 under `user`. Attaches the target to the role and detaches the actor within one database transaction. Post-commit, dispatches `UserRoleRevoked`, `UserRoleAssigned`, and `AdministratorHandedOver`, and queues `AdministratorRoleReceivedNotification` to the target and `AdministratorRoleHandedOverNotification` to the actor.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user does not hold `owner_role`: the middleware `identity.owner` refuses everyone else, a Global Admin included, and the Action checks again).
  - HTTP 422: Validation error (`"The selected user is invalid."`, `"You already hold the administrator role."`, `"The user already holds the administrator role."`, `"The user has not verified their email address."`, or `"The user is suspended."` under `user`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `POST /api/identity/admin/users/{user}/suspension`
- **Route Name**: `identity.admin.users.suspend`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `reason` (`?string`, optional): Optional management reason (at most 500 characters).
- **Behavior**: Calls `SuspendUserAction`. Validates that `{user}` is a well-formed key and finds the target user model, otherwise returning HTTP 404. Authorizes `identity.suspend-user`. Refuses if the target is already suspended, returning HTTP 422 with `"The user is already suspended."` under `user`. Locks the target profile with `lockForUpdate()`, sets `suspended_at = now()`, ends active sessions when the `database` session driver is configured, clears the user's remember-me token, and deletes the user's password reset token (a store that is a table is skipped when the table does not exist) and the user's open email change. Post-commit, dispatches `UserSuspended` and sends queued `UserSuspendedNotification` to the target.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, the target does not rank strictly below the actor, or the target is the actor).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 422: Validation error (reason exceeds 500 characters under `reason`, or user already suspended under `user`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `POST /api/identity/admin/users/{user}/reinstatement`
- **Route Name**: `identity.admin.users.reinstate`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `reason` (`?string`, optional): Optional management reason (at most 500 characters).
- **Behavior**: Calls `ReinstateUserAction`. Validates that `{user}` is a well-formed key and finds the target user model, otherwise returning HTTP 404. Authorizes `identity.suspend-user`. Refuses if the target is not suspended, returning HTTP 422 with `"The user is not suspended."` under `user`. Locks the target profile with `lockForUpdate()`, sets `suspended_at = null`, and saves. Post-commit, dispatches `UserReinstated` and sends queued `UserReinstatedNotification` to the target.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, the target does not rank strictly below the actor, or the target is the actor).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 422: Validation error (reason exceeds 500 characters under `reason`, or user not suspended under `user`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `DELETE /api/identity/admin/users/{user}`
- **Route Name**: `identity.admin.users.destroy`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `reason` (`?string`, optional): Optional management reason (at most 500 characters).
- **Behavior**: Calls `DeleteUserAction`. Validates that `{user}` is a well-formed key and finds the target user model, otherwise returning HTTP 404. Authorizes `identity.delete-user`. Refuses deletion if the target is the sole remaining holder of the owner role, returning HTTP 422 with `"The user is the only holder of a protected role and cannot be deleted."` under `user`. Reads the target email address prior to deletion. Within a database transaction, reserves the username of the deleted user in `identity_username_reservations` for `username.reservation_days`, ends active sessions when the `database` session driver is configured, deletes the password reset token of the user (skipped when the token table does not exist), and deletes the host user model, removing the profile, role pivots, and passkeys via foreign key cascades. Post-commit, dispatches `UserDeleted` and sends queued `UserDeletedNotification` on demand to the recorded email address when present.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, the target does not rank strictly below the actor, or the target is the actor).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 422: Validation error (reason exceeds 500 characters under `reason`, or sole holder of the owner role under `user`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `PUT /api/identity/admin/users/{user}/email`
- **Route Name**: `identity.admin.users.email.update`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<sensitive-limiter>`
- **Request Fields**:
  - `email` (`string`, required): The new address. It is trimmed and lower-cased, must be a valid address of at most 255 characters, must not belong to another user and must differ from the current address.
- **Behavior**: Calls `ChangeUserEmailAction`. Validates that `{user}` is a well-formed key and finds the target user model, otherwise returning HTTP 404. Authorizes `identity.change-user-email`. Within one database transaction it locks the user row, validates the address, ends the sessions of the target when the `database` session driver is configured, clears the remember-me token, deletes the password reset token of the old address, then writes the new address at once with `email_verified_at` cleared, deletes the open email change of the target and writes an applied row to the history of email changes. The change does not wait for a cooling-off period and needs no confirmation by the user. A suspended target is allowed. Post-commit, it queues the verification mail to the new address (when the user model implements `MustVerifyEmail`), queues `EmailChangedByAdministratorNotification` to the old and to the new address and dispatches `UserEmailChangedByAdministrator`. The history cannot tell this change from a change the user made: the event and the notices do.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, the target does not rank strictly below the actor, or the target is the actor).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 422: Validation error under `email` (missing, malformed, longer than 255 characters, taken by another user, or the same as the current address).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /api/identity/admin/users/{user}/email-changes`
- **Route Name**: `identity.admin.users.email-changes.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `throttle:<admin-limiter>`
- **Request Fields**: None.
- **Behavior**: Calls `ListEmailChangesAction`. Validates that `{user}` is a well-formed key and finds the target user model, otherwise returning HTTP 404. Authorizes `identity.change-user-email`. Answers the applied email changes of the target, newest first (by apply time, then by row). The open change of the target is not listed. A read needs no password confirmation. The administrator checks a claim by writing to the old address. The stored old addresses are personal data and are kept for `email_change.history_days` days.
- **JSON Result**: HTTP 200 array of `EmailChangeData` objects containing `old_email`, `new_email` and `changed_at` (ISO 8601); an empty array when the target has no history.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, the target does not rank strictly below the actor, or the target is the actor).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 429: Too many requests.

#### `GET /api/identity/admin/roles`
- **Route Name**: `identity.admin.roles.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `throttle:<admin-limiter>`
- **Request Fields**: None.
- **Behavior**: Returns all roles ordered by slug with their mapped abilities in sorted order.
- **JSON Result**: HTTP 200 array of `RoleData` objects: `slug`, `name`, `description`, `owner`, `tier`, `domain`, `abilities`, `holders`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 429: Too many requests.

#### `GET /api/identity/admin/roles/{role}`
- **Route Name**: `identity.admin.roles.show`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `throttle:<admin-limiter>`
- **Request Fields**: None (route parameter `{role}`).
- **Behavior**: Returns the role matching the slug with its mapped abilities in sorted order. The slug is trimmed and lower-cased before the lookup. An unknown slug returns HTTP 404.
- **JSON Result**: HTTP 200 `RoleData` object: `slug`, `name`, `description`, `owner`, `tier`, `domain`, `abilities`, `holders`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 404: Role not found.
  - HTTP 429: Too many requests.

#### `GET /api/identity/admin/abilities`
- **Route Name**: `identity.admin.abilities.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `throttle:<admin-limiter>`
- **Request Fields**: None.
- **Behavior**: Returns all registered abilities in the application catalogue in sorted order.
- **JSON Result**: HTTP 200 array of ability name strings.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 429: Too many requests.

#### `POST /api/identity/admin/roles`
- **Route Name**: `identity.admin.roles.store`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `name` (`string`, required): Human-readable role name.
  - `slug` (`string`, required): Unique role slug.
  - `description` (`?string`, nullable): Optional role description.
  - `tier` (`?string`, nullable): `global_admin`, `domain_admin` or `ordinary` (the default). A Global Admin may not create a role of tier `global_admin` (HTTP 403); the Owner may.
  - `domain` (`?string`, nullable): A domain that the ability catalogue contains (section 9, "The role hierarchy"); required for the tier `domain_admin`. An unknown domain is HTTP 422 under `domain`.
- **Behavior**: Calls `CreateRoleAction`. Normalizes name, slug, and description. Rejects the slug of the owner role (`identity.owner_role`) with HTTP 422 under `slug` (`"The slug is reserved."`). Rejects invalid or duplicate slugs with HTTP 422. Dispatches `RoleCreated`.
- **JSON Result**: HTTP 201 `RoleData` object: `slug`, `name`, `description`, `owner`, `tier`, `domain`, `abilities`, `holders`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin).
  - HTTP 422: Validation error (missing fields, wrong types, invalid slug, duplicate slug, or the slug of the owner role under `slug`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `PATCH /api/identity/admin/roles/{role}`
- **Route Name**: `identity.admin.roles.update`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `name` (`string`, required): Human-readable role name.
  - `description` (`?string`, nullable): Optional role description.
  - `tier` (`?string`, optional): The new tier; absent keeps it. The actor must be allowed to define both the present and the new tier (a Global Admin moves a role only between `ordinary` and `domain_admin`; the Owner freely).
  - `domain` (`?string`, optional): The new domain; absent keeps it, `null` clears it. The domain must be known, a `domain_admin` role keeps one, and every ability the role maps must belong to it (HTTP 422 under `domain`).
- **Behavior**: Looks up the role by slug from the route parameter, returning HTTP 404 when missing. Calls `UpdateRoleAction`. Forbids updating the owner role (`identity.owner_role`), returning HTTP 403 with the exception's message. Leaves the slug unchanged and ignores any slug field in the body. Changes the tier and the domain only when the body names them. Dispatches `RoleUpdated`.
- **JSON Result**: HTTP 200 `RoleData` object: `slug`, `name`, `description`, `owner`, `tier`, `domain`, `abilities`, `holders`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, attempting to modify the owner role, or attempting to define a role of a tier that is not below the actor's).
  - HTTP 404: Role not found.
  - HTTP 422: Validation error (missing name, empty name, or invalid field types).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `DELETE /api/identity/admin/roles/{role}`
- **Route Name**: `identity.admin.roles.destroy`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**: None (route parameter `{role}`).
- **Behavior**: Looks up the role by slug from the route parameter, returning HTTP 404 when missing. Calls `DeleteRoleAction`. Forbids deleting the owner role (`identity.owner_role`), returning HTTP 403 with the exception's message. Refuses deleting the default role or a role held by any user, returning HTTP 422 under `role` with the exception's message. Deletes the role and dispatches `RoleDeleted`.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, attempting to delete the owner role, or attempting to delete a role of a tier that is not below the actor's).
  - HTTP 404: Role not found.
  - HTTP 422: Validation error (role in use: held by users or designated as default role under `role`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `PUT /api/identity/admin/roles/{role}/abilities`
- **Route Name**: `identity.admin.roles.abilities.sync`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.admin`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**:
  - `abilities` (`array`, present): List of ability string identifiers to map to the role. An empty list removes all mapped abilities.
- **Behavior**: Looks up the role by slug from the route parameter, returning HTTP 404 when missing. Calls `SyncRoleAbilitiesAction`. Forbids modifying the owner role (`identity.owner_role`), returning HTTP 403 with the exception's message. Refuses unknown abilities, abilities reserved by Identity, and (for a role that has a domain) abilities of another domain, returning HTTP 422 under `abilities` with the exception's message. Attaches missing abilities and detaches omitted abilities, dispatching `RoleAbilitiesMapped` when changes occur. Reads the role freshly after synchronization and returns the updated `RoleData`.
- **JSON Result**: HTTP 200 `RoleData` object: `slug`, `name`, `description`, `owner`, `tier`, `domain`, `abilities`, `holders`.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (authenticated user is neither the Owner nor a Global Admin, attempting to set abilities for the owner role, or for a role of a tier that is not below the actor's).
  - HTTP 404: Role not found.
  - HTTP 422: Validation error (missing abilities field, non-array, non-string items, unknown ability, or reserved ability under `abilities`).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

### 4.9 Role Assignment Routes

Identity provides endpoints by which the Owner, a Global Admin and a Domain Admin assign and revoke the roles of existing users and inspect the roles that they may assign, by the table of section 9, "The role hierarchy" (the Owner every role but the owner role; a Global Admin the roles of tier `domain_admin` and `ordinary`; a Domain Admin the ordinary roles of their domains), and only for a user who ranks strictly below the actor (the Owner reaches every user). Any other signed-in user is refused with HTTP 403. The owner role is never assigned or revoked through these routes (the handover is the only way over HTTP).

#### `PUT /api/identity/users/{user}/roles/{role}`
- **Route Name**: `identity.users.roles.assign`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**: None (route parameters `{user}` and `{role}`).
- **Behavior**: Calls `ListAssignableRolesAction` to obtain the assignable roles for the authenticated actor. Refuses with HTTP 403 (with no message) if the role slug is not among the actor's assignable roles; this uniform HTTP 403 response covers a role that does not exist, the owner role, a role that the actor's tier may not give and an actor who may not give roles. Only after the role check succeeds is the `{user}` looked up via `UserKey::find()`, returning HTTP 404 for an invalid or unknown user key. Calls `AssignRoleAction` with the actor, target user, and role slug; an authorization failure (including a target who does not rank strictly below the actor) is turned into the same uniform HTTP 403 response with no message. When the assignment succeeds or when the user already holds the role, returns HTTP 204.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (role not assignable by the actor: a role that does not exist, the owner role, a role that the actor's tier may not give, or an actor who may not give roles).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `DELETE /api/identity/users/{user}/roles/{role}`
- **Route Name**: `identity.users.roles.revoke`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `identity.confirm:<identity.confirmation_timeout>`, `throttle:<admin-limiter>`
- **Request Fields**: None (route parameters `{user}` and `{role}`).
- **Behavior**: Calls `ListAssignableRolesAction` to obtain the assignable roles for the authenticated actor. Refuses with HTTP 403 (with no message) if the role slug is not among the actor's assignable roles; this uniform HTTP 403 response covers a role that does not exist, the owner role, a role that the actor's tier may not give and an actor who may not give roles. Only after the role check succeeds is the `{user}` looked up via `UserKey::find()`, returning HTTP 404 for an invalid or unknown user key. Calls `RevokeRoleAction` with the actor, target user, and role slug; an authorization failure (including a target who does not rank strictly below the actor) is turned into the same uniform HTTP 403 response with no message. When the revocation succeeds or when the user does not hold the role, returns HTTP 204.
- **JSON Result**: HTTP 204 (empty body).
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 403: Forbidden (role not assignable by the actor: a role that does not exist, the owner role, a role that the actor's tier may not give, or an actor who may not give roles).
  - HTTP 404: User not found (or `{user}` is not a valid key for the configured user model).
  - HTTP 423: Password confirmation required or expired.
  - HTTP 429: Too many requests.

#### `GET /api/identity/assignable-roles`
- **Route Name**: `identity.assignable-roles.index`
- **Middleware**: `identity.api`, `auth:<identity.api.guard>`, `throttle:<admin-limiter>`
- **Request Fields**: None.
- **Behavior**: Calls `ListAssignableRolesAction` for the authenticated actor. Returns a JSON array of `AssignableRoleData` objects for the roles the actor is permitted to assign, ordered by slug.
- **JSON Result**: HTTP 200 array of `AssignableRoleData` objects (`slug`, `name`, `description`). Returns `[]` when none.
- **Failure Responses**:
  - HTTP 401: Unauthenticated.
  - HTTP 429: Too many requests.

### 4.10 Screens a Frontend Provides

Identity registers no screen and resolves no page: a screen is a page that a frontend shows, and a frontend defines its own `web` routes for the screens below, so that every frontend has the same route names and paths and a link in a mail or a bookmark outlives a change of frontend. The class `Studeo\Identity\Screens` gives the same list as data: `Screens::all()`, `Screens::name($key)`, `Screens::path($key)`, `Screens::middleware($key)`, `Screens::then($key, $verb)`, `Screens::group($key)`, `Screens::feature($key)` and `Screens::available($key)`. A guest screen keeps the route name that Fortify gives it and the path that the host gave Fortify (`fortify.paths.<name>`); every other screen is named `identity.screens.<key>`. The key `then` names, by the verb `store`, `update` or `destroy`, the key of the screen to which a successful action of the screen leads; a screen without an entry for a verb leaves the user on the screen with a status message. A frontend never takes the address to go to from the referer of the request.

The requirements, in the order of the middleware that `Screens::middleware($key)` returns: `guest` (`guest:<guard>`), `auth` (`auth:<guard>`), `confirm` (the password confirmation of the `web` routes, `password.confirm:,<identity.confirmation_timeout>`), `admin` (`identity.admin`, the Owner and the Global Admins), `owner` (`identity.owner`, the holder of the owner role only) and `pending-login` (`identity.pending-login`, a sign-in that waits for the second factor).

A screen whose form posts to a route of Fortify, or whose capability is a Fortify feature, depends on the route group `credentials` and, where Fortify has a feature for it, on that feature: `register` on `registration`, `password.request` and `password.reset` on `reset-passwords`, `verification.notice` on `email-verification`, `two-factor.login` and `account.two-factor.show` on `two-factor-authentication`, `account.passkeys.index` on `passkeys` and `account.password.edit` on `update-passwords`; `login` and `password.confirm` need the group only. `Screens::group($key)` and `Screens::feature($key)` name them (null when a screen needs none) and `Screens::available($key)` is true when the group and the feature are on. A frontend never registers the route of a screen that is not available, so that its address answers 404 like the routes that Identity does not register for the same reason. The other screens call Actions and are always available.

<!-- generated:screens -->
| Key | Route name | Path | Requires | Then |
| --- | --- | --- | --- | --- |
| `login` | `login` | `/login` | guest | `store=account.profile.edit` |
| `register` | `register` | `/register` | guest |  |
| `password.request` | `password.request` | `/forgot-password` | guest |  |
| `password.reset` | `password.reset` | `/reset-password/{token}` | guest |  |
| `two-factor.login` | `two-factor.login` | `/two-factor-challenge` | guest, pending-login |  |
| `verification.notice` | `verification.notice` | `/email/verify` | auth |  |
| `password.confirm` | `password.confirm` | `/user/confirm-password` | auth |  |
| `account.profile.edit` | `identity.screens.account.profile.edit` | `/identity/account/profile` | auth |  |
| `account.username.edit` | `identity.screens.account.username.edit` | `/identity/account/username` | auth, confirm |  |
| `account.password.edit` | `identity.screens.account.password.edit` | `/identity/account/password` | auth, confirm |  |
| `account.two-factor.show` | `identity.screens.account.two-factor.show` | `/identity/account/two-factor` | auth, confirm |  |
| `account.passkeys.index` | `identity.screens.account.passkeys.index` | `/identity/account/passkeys` | auth, confirm |  |
| `account.sessions.index` | `identity.screens.account.sessions.index` | `/identity/account/sessions` | auth |  |
| `account.email.edit` | `identity.screens.account.email.edit` | `/identity/account/email` | auth |  |
| `account.deletion.show` | `identity.screens.account.deletion.show` | `/identity/account/deletion` | auth, confirm | `destroy=login` |
| `admin.users.index` | `identity.screens.admin.users.index` | `/identity/admin/users` | auth, admin |  |
| `admin.users.create` | `identity.screens.admin.users.create` | `/identity/admin/users/create` | auth, admin | `store=admin.users.index` |
| `admin.users.show` | `identity.screens.admin.users.show` | `/identity/admin/users/{user}` | auth, admin | `destroy=admin.users.index` |
| `admin.roles.index` | `identity.screens.admin.roles.index` | `/identity/admin/roles` | auth, admin |  |
| `admin.roles.create` | `identity.screens.admin.roles.create` | `/identity/admin/roles/create` | auth, admin | `store=admin.roles.show` |
| `admin.roles.show` | `identity.screens.admin.roles.show` | `/identity/admin/roles/{role}` | auth, admin | `destroy=admin.roles.index` |
| `admin.roles.edit` | `identity.screens.admin.roles.edit` | `/identity/admin/roles/{role}/edit` | auth, admin | `update=admin.roles.show` |
| `owner.handover.show` | `identity.screens.owner.handover.show` | `/identity/owner/handover` | auth, owner | `store=account.profile.edit` |
| `users.roles.edit` | `identity.screens.users.roles.edit` | `/identity/users/{user}/roles` | auth |  |
<!-- /generated:screens -->

A frontend that needs routes that process a form (an Inertia page posts to one) names them like the resource routes of Laravel with the same prefix, for example `identity.screens.admin.roles.store`, `identity.screens.admin.roles.update` and `identity.screens.admin.roles.destroy`; Fortify's own processing routes (`login.store`, `two-factor.enable`, ...) stay Fortify's, and the routes that answer JSON are the API of 4.0 to 4.9. The restricted-account redirects of section 3 (`redirect_routes.for_password_change`, `for_second_factor` and `for_email_verification`) take the names of these screens: the recommended values, which the install command of a frontend writes, are `identity.screens.account.password.edit`, `identity.screens.account.two-factor.show` and `verification.notice`.

### 4.11 The Administrator Handover

The administrator role (`identity.owner_role`) has exactly one holder at any moment. This section is the whole workflow, from the first administrator to the handover and what it changes. It is the only way over HTTP to move that role, and it is never reachable through the role routes of 4.9, which refuse the owner role.

#### Who holds the role first
- The first administrator is created by `php artisan identity:admin` or by `IdentityAdminSeeder` (see "First Administrator Bootstrap"). Both refuse or do nothing when an administrator already exists. No route creates an administrator.
- From then on the role changes hands only by the handover below. Identity provides no other route, Action or command that moves it. A developer can still change it in code or in the database, which is outside the contract and writes none of the events or notifications below.

#### Preconditions
The handover is allowed only when all of these hold, and each failure has a fixed answer:

| # | Condition | Failure |
| --- | --- | --- |
| 1 | The caller is signed in | HTTP 401 |
| 2 | The caller holds the administrator role, the owner role (`identity.admin` on the route admits the Owner and a Global Admin; the Action refuses everyone who does not hold the owner role) | HTTP 403 |
| 3 | The caller confirmed the password within `identity.confirmation_timeout` seconds (900 by default) | the confirmation answer of `identity.confirm` (the route is not reached) |
| 4 | The request is within the administrator limiter | HTTP 429 |
| 5 | `user` is present and is the well-formed key of an existing user | HTTP 422 under `user`: `"The selected user is invalid."` |
| 6 | The target is not the caller | HTTP 422 under `user`: `"You already hold the administrator role."` |
| 7 | The target does not already hold the role | HTTP 422 under `user`: `"The user already holds the administrator role."` |
| 8 | The target has a verified email address (`email_verified_at` is not null) | HTTP 422 under `user`: `"The user has not verified their email address."` |
| 9 | The target is not suspended | HTTP 422 under `user`: `"The user is suspended."` |

The target need not hold any other role, have a second factor, or have signed in before. There is no acceptance step: the target is not asked, and the role moves at once.

#### What happens, in order
1. The route middleware of conditions 1 to 4 runs. A failure ends the request before any lookup.
2. The controller validates `user` and looks the target up with the configured user key. An invalid or unknown key answers 422 under `user` with one uniform message.
3. `HandOverAdministratorAction` starts a database transaction and locks the administrator role row with `lockForUpdate()`. A missing role throws `RoleNotFoundException`.
4. Still inside the transaction and after the lock, it authorizes `identity.manage-roles` for the caller and refuses a caller who does not hold the owner role (a Global Admin). Authorizing after the lock means that two handovers started together run one after the other and the second reads the roles that the first committed.
5. It checks conditions 6 to 9 in that order; the first failure is the only one reported.
6. It attaches the role to the target and detaches it from the caller, in the same transaction. No failure can leave the role with no holder or with two.
7. After the commit it dispatches `UserRoleRevoked` (the caller), `UserRoleAssigned` (the target) and `AdministratorHandedOver`, all carrying the caller as the actor.
8. It then sends two queued mails: `AdministratorRoleReceivedNotification` to the target ("You are now the administrator") and `AdministratorRoleHandedOverNotification` to the caller ("You are no longer the administrator"). Each tells the reader whom to contact if the handover was not expected. The mails need a working queue (see "Queue Requirement").
9. The route answers HTTP 204 with an empty body.

#### What it changes
- The caller stops being an administrator at once: authorization reads the roles on every request, so a session that is still open loses every administrative route, and the next request to one answers 403. The caller keeps every other role they hold and is not given a replacement.
- The target is an administrator from the next request. With `require_second_factor` set to `'admins'` or `true`, a target without a second factor is restricted (HTTP 428) until they set one up; the handover does not check for one.
- Nothing is undone automatically. The former administrator cannot take the role back. Only the new administrator can hand it on, including back.
- The role moves alone. The other roles of both users stay as they are.

#### Guards that keep the one holder
- The last holder of the owner role cannot be revoked or deleted (`LastOwnerException`), and the owner role cannot be assigned or revoked through the routes of 4.9 or by `SyncRolesAction`.
- The Owner cannot be suspended or deleted by anyone (the Owner ranks above everyone, so the rule of section 9 refuses every actor), which is why the handover comes first when the Owner leaves.
- The owner role cannot be edited, deleted or mapped to abilities through the role Actions.

#### What a frontend provides
A frontend provides the screen `owner.handover.show` (4.10), which requires `auth` and `owner` (a Global Admin does not reach it) and whose `store` leads to `account.profile.edit`. The screen must send the request only after the confirmation of the password is fresh, must name the target user and say that the caller loses the role at once, and must show the messages of the table above at the field `user`. It offers only users who can receive the role (not the caller, not an administrator, verified, not suspended); Identity still checks all of it.

---

## 5. Events

### Framework and Fortify Events Dispatched
- `Illuminate\Auth\Events\Registered`: Dispatched upon successful registration.
- `Illuminate\Auth\Events\Login`: Dispatched upon successful authentication.
- `Illuminate\Auth\Events\Failed`: Dispatched upon authentication failure.
- `Illuminate\Auth\Events\Logout`: Dispatched upon user sign-out.
- `Illuminate\Auth\Events\Lockout`: Dispatched when a rate limiter locks out an IP/login.
- `Illuminate\Auth\Events\PasswordReset`: Dispatched after password reset completion. A listener observes this event: when `invited_at` is set and `invitation_accepted_at` is null, it sets `invitation_accepted_at = now()` (transitioning invitation status to accepted) and marks the user's email address as verified if it is not already verified, because successfully completing the mailed password reset link proves control of the mailbox. A suspended profile is ignored.
- `Laravel\Fortify\Events\TwoFactorAuthenticationChallenged`: Dispatched when login requires a 2FA challenge.
- `Laravel\Fortify\Events\TwoFactorAuthenticationEnabled`: Dispatched when 2FA is initiated.
- `Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed`: Dispatched when 2FA code is confirmed.
- `Laravel\Fortify\Events\TwoFactorAuthenticationDisabled`: Dispatched when 2FA is turned off.
- `Laravel\Fortify\Events\RecoveryCodeReplaced`: Dispatched when a recovery code is used and replaced during two-factor login.
- `Laravel\Passkeys\Events\PasskeyDeleted`: Dispatched when a passkey is deleted.

### Package Events

<!-- generated:events -->
| Event | Constructor properties |
| --- | --- |
| `Studeo\Identity\Events\AdministratorHandedOver` | `$fromUserId: string\|int, $toUserId: string\|int` |
| `Studeo\Identity\Events\DeletingAccount` | `$user: Illuminate\Database\Eloquent\Model` |
| `Studeo\Identity\Events\EmailChangeApplied` | `$userId: string\|int, $oldEmail: string, $newEmail: string` |
| `Studeo\Identity\Events\EmailChangeCancelled` | `$userId: string\|int, $newEmail: string` |
| `Studeo\Identity\Events\EmailChangeRequested` | `$userId: string\|int, $oldEmail: string, $newEmail: string` |
| `Studeo\Identity\Events\OtherDevicesLoggedOut` | `$userId: string\|int` |
| `Studeo\Identity\Events\RoleAbilitiesMapped` | `$roleId: int, $slug: string, $attached: array, $detached: array` |
| `Studeo\Identity\Events\RoleCreated` | `$roleId: int, $slug: string, $name: string` |
| `Studeo\Identity\Events\RoleDeleted` | `$roleId: int, $slug: string` |
| `Studeo\Identity\Events\RoleUpdated` | `$roleId: int, $slug: string, $name: string` |
| `Studeo\Identity\Events\UserDeleted` | `$userId: string\|int, $actorId: string\|int, $userEmail: ?string, $reason: ?string` |
| `Studeo\Identity\Events\UserEmailChangedByAdministrator` | `$userId: string\|int, $actorId: string\|int, $oldEmail: string, $newEmail: string` |
| `Studeo\Identity\Events\UserInvited` | `$userId: string\|int, $inviterId: string\|int, $isResend: bool` |
| `Studeo\Identity\Events\UserProfileUpdated` | `$userId: string\|int, $changedFields: array` |
| `Studeo\Identity\Events\UserReinstated` | `$userId: string\|int, $actorId: string\|int, $reason: ?string` |
| `Studeo\Identity\Events\UserRoleAssigned` | `$user: Illuminate\Database\Eloquent\Model, $roleSlug: string, $actorId: string\|int\|null` |
| `Studeo\Identity\Events\UserRoleRevoked` | `$user: Illuminate\Database\Eloquent\Model, $roleSlug: string, $actorId: string\|int\|null` |
| `Studeo\Identity\Events\UserSuspended` | `$userId: string\|int, $actorId: string\|int, $reason: ?string` |
| `Studeo\Identity\Events\UsernameChanged` | `$user: Illuminate\Database\Eloquent\Model, $oldUsername: string, $newUsername: string` |
<!-- /generated:events -->

Each class of `Events/` is a row of the table above. What each event means:

- `Studeo\Identity\Events\UserProfileUpdated`: Dispatched after transaction commit when profile attributes (`bio`, `phone`, `avatar`, `timezone`) are modified; an upload or a removal of the avatar changes `avatar`. Carries `$userId` (`int|string`) and `$changedFields` (`array`). Dispatched only if at least one field changed.
- `Studeo\Identity\Events\UsernameChanged`: Dispatched after the transaction commits and only when the username changed. Carries `$user`, `$oldUsername`, and `$newUsername`. Listener sends `UsernameChangedNotification` to the user's primary email. The mail names the old and the new username, tells the user to reset the password and contact support if they did not make the change, and carries no secret.
- Sign-in method notices: Identity dispatches no event of its own for them. A listener on the events of `laravel/passkeys` and `laravel/fortify` queues one `SignInMethodChangedNotification` to the `email` attribute of the user when a passkey is registered (`PasskeyRegistered`) or deleted (`PasskeyDeleted`), when the authenticator secret becomes active (`TwoFactorAuthenticationConfirmed`), when an active authenticator secret is turned off (`TwoFactorAuthenticationDisabled`; the turning off of a set-up that was never confirmed sends nothing), when the recovery codes are regenerated (`RecoveryCodesGenerated`), and when a password is changed (`PasswordUpdatedViaController`) or reset (`Illuminate\Auth\Events\PasswordReset`). The set-up of a secret that is not yet confirmed (`TwoFactorAuthenticationEnabled`) and the use of a recovery code (`RecoveryCodeReplaced`) send nothing, and neither does the reset that accepts an invitation, because it sets the first password. The mail names what changed (and the name of the passkey where there is one), says when, and tells the user to reset the password (choosing to remove the passkeys) and contact support if they did not do it; it carries no code, no secret and no data of a device. The notice cannot be switched off.
- `Studeo\Identity\Events\UserRoleAssigned`: Dispatched when a role is assigned to a user. Carries `$user`, `$roleSlug`, and `$actorId` (null when no user acted: registration, the console command, the seeder).
- `Studeo\Identity\Events\UserRoleRevoked`: Dispatched when a role is revoked from a user. Carries `$user`, `$roleSlug`, and `$actorId` (null when no user acted).
- `Studeo\Identity\Events\RoleCreated`: Dispatched after creating a role. Carries `$roleId` (`int`), `$slug` (`string`), and `$name` (`string`).
- `Studeo\Identity\Events\RoleUpdated`: Dispatched after updating a role's name or description. Carries `$roleId` (`int`), `$slug` (`string`), and `$name` (`string`).
- `Studeo\Identity\Events\RoleDeleted`: Dispatched after deleting a role. Carries `$roleId` (`int`) and `$slug` (`string`).
- `Studeo\Identity\Events\RoleAbilitiesMapped`: Dispatched after mapping, unmapping, or syncing abilities of a role when changes occur. Carries `$roleId` (`int`), `$slug` (`string`), `$attached` (`array`), and `$detached` (`array`).
- `Studeo\Identity\Events\OtherDevicesLoggedOut`: Dispatched after the sessions of the user other than the current one have been deleted and the remember-me token cleared. Carries `$userId` (`int|string`).
- `Studeo\Identity\Events\EmailChangeCancelled`: Dispatched after a pending email change has been discarded by the signed-in user, cancelled from the link sent to the old address, or discarded by a password reset or a password change. Carries `$userId` (`int|string`) and `$newEmail` (`string`).
- `Studeo\Identity\Events\DeletingAccount`: Dispatched inside the deletion transaction after the check for the last holder of the owner role and before anything is deleted. Carries `$user`. Listeners may call `$event->veto(string $reason)`; the first reason is kept; a veto aborts the deletion and nothing is deleted. The veto applies to self-deletion only: `DeleteUserAction`, the deletion of a user by an administrator, does not dispatch `DeletingAccount`, so no listener can veto it.
- `Studeo\Identity\Events\UserInvited`: Dispatched when a user is invited or an invitation is resent. Carries `$userId`, `$inviterId`, and `$isResend` (`bool`).
- `Studeo\Identity\Events\AdministratorHandedOver`: Dispatched after administrator handover transaction commit. Carries `$fromUserId` and `$toUserId`. The handover also dispatches `UserRoleRevoked` and `UserRoleAssigned`.
- `Studeo\Identity\Events\UserSuspended`: Dispatched after user suspension transaction commit. Carries `$userId`, `$actorId`, and `$reason` (`?string`).
- `Studeo\Identity\Events\UserReinstated`: Dispatched after user reinstatement transaction commit. Carries `$userId`, `$actorId`, and `$reason` (`?string`).
- `Studeo\Identity\Events\UserEmailChangedByAdministrator`: Dispatched after an administrator's change of the email address of a user has been committed and the mails are queued. Carries `$userId`, `$actorId`, `$oldEmail` and `$newEmail`.
- `Studeo\Identity\Events\UserDeleted`: Dispatched after user deletion transaction commit, for the administrator's deletion and for the user's own deletion. Carries `$userId`, `$actorId`, `$userEmail` (`?string`), and `$reason` (`?string`). For an own deletion `$actorId` equals `$userId` and `$reason` is null.
- `Studeo\Identity\Events\EmailChangeRequested`: Dispatched after a change of the email address has been requested and the mails are queued. Carries `$userId` (`int|string`), `$oldEmail` (`string`) and `$newEmail` (`string`).
- `Studeo\Identity\Events\EmailChangeApplied`: Dispatched after a confirmed email change has been applied and the mails are queued. Carries `$userId` (`int|string`), `$oldEmail` (`string`) and `$newEmail` (`string`).

`EmailChangeRequested` is dispatched when a change of the email address is requested, `EmailChangeApplied` when it is applied.

---

## 6. Contracts and Data Transfer Objects

Applications and sibling packages interact with Identity across package boundaries exclusively through `Contracts/` and `Data/`. Eloquent models and internal entities are never returned across package boundaries. Identity's own JSON uses snake_case keys; `OutputData` automatically maps camelCase property names to snake_case keys. Fortify's own response shapes are preserved as Fortify defines them.

### 6.1 `Studeo\Identity\Contracts\UserLookupContract`
Public interface for cross-package author and role lookups:
```php
namespace Studeo\Identity\Contracts;

use Studeo\Identity\Data\AuthorData;

interface UserLookupContract
{
    /**
     * Find author metadata by user identifier for byline presentation.
     */
    public function findAuthor(int|string $id): ?AuthorData;

    /**
     * Find author metadata by username for public profile routing.
     */
    public function findAuthorByUsername(string $username): ?AuthorData;

    /**
     * Determine if the user holds the given role slug.
     */
    public function hasRole(int|string $id, string $roleSlug): bool;
}
```

Identity binds the contract to `Studeo\Identity\Services\UserLookupService`. `findAuthor` answers the author of an existing user who has a profile, also when the account is suspended, and null for an unknown, deleted or profile-less user. `findAuthorByUsername` trims the username, compares it in lower case, and answers null for an unknown, deleted or suspended user. `hasRole` is true only when the user exists and holds the role with that slug; the slug is trimmed and lower-cased before it is compared. None of them returns a model or an email address.

### 6.2 `Studeo\Identity\Data\AuthorData`
The public DTO returned across package boundaries.
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class AuthorData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public string $name`
  - `public string $username`
  - `public ?string $avatar` (the address of the picture to show)
  - `public ?string $avatarSrcset` (the `srcset` of an uploaded picture, null for an https address)
- **JSON Serialization**: Serialized using snake_case keys (`id`, `name`, `username`, `avatar`, `avatar_srcset`).
- **Boundary Invariant**: Strictly omits email address, phone, and role lists.

### 6.3 `Studeo\Identity\Data\UserData`
The internal DTO representing full user account state for Identity's own endpoints (`GET /api/identity/profile`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class UserData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public string $name`
  - `public string $username`
  - `public string $email`
  - `public bool $emailVerified`
  - `public bool $twoFactorEnabled`
  - `public bool $hasPasskeys`
  - `public array $roles`
  - `public ?string $bio`
  - `public ?string $phone`
  - `public ?string $avatar` (the address of the picture to show)
  - `public ?string $avatarSrcset`
  - `public ?string $timezone`
  - `public ?PendingEmailData $pendingEmail` (6.9)
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`email_verified`, `two_factor_enabled`, `has_passkeys`, `avatar`, `avatar_srcset`, `pending_email`, and inside it `applies_at`).
- **Scope Invariant**: Never exposed on `UserLookupContract` and never returned to sibling packages.

### 6.4 `Studeo\Identity\Data\AdminUserData`
The administrative DTO returned upon inviting users (`POST /api/identity/admin/users`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class AdminUserData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public string $name`
  - `public string $username`
  - `public string $email`
  - `public array $roles`
  - `public string $invitationStatus` (`'pending'` or `'accepted'`)
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`invitation_status`).

### 6.5 `Studeo\Identity\Data\PasskeyData`
The DTO representing an authenticated user's registered passkey (`GET /api/identity/passkeys`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class PasskeyData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public string $name`
  - `public ?string $createdAt`
  - `public ?string $lastUsedAt`
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`id`, `name`, `created_at`, `last_used_at`).

### 6.6 `Studeo\Identity\Data\RoleData`
The administrative DTO representing role details and mapped abilities (`GET /api/identity/admin/roles`, `GET /api/identity/admin/roles/{role}`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class RoleData extends OutputData`
- **Properties**:
  - `public string $slug`
  - `public string $name`
  - `public ?string $description`
  - `public bool $owner`
  - `public string $tier`: `global_admin`, `domain_admin` or `ordinary` (the owner role is `ordinary` in the column and is told by `owner`).
  - `public ?string $domain`: the domain of the role, or null.
  - `public array $abilities`
  - `public int $holders`: the number of users who hold the role.
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`slug`, `name`, `description`, `owner`, `tier`, `domain`, `abilities`, `holders`). Contains no database identifier or timestamps.
- **Owner Invariant**: The `owner` flag evaluates to `true` for the owner role (`identity.owner_role`) and `false` for any other role.

### 6.7 `Studeo\Identity\Data\SessionData`
The DTO of one active session of the signed-in user (`GET /api/identity/sessions`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class SessionData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public ?string $ipAddress`
  - `public ?string $userAgent`
  - `public string $label`
  - `public int $lastActivity`
  - `public bool $isCurrentDevice`
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`id`, `ip_address`, `user_agent`, `label`, `last_activity`, `is_current_device`). The `id` is the SHA-256 hash of the session identifier, never the identifier itself; `last_activity` is a Unix timestamp.

### 6.8 `Studeo\Identity\Data\AssignableRoleData`
The DTO of one role the signed-in user may assign (`GET /api/identity/assignable-roles`). It carries no abilities and no owner flag: the roles that Identity reserves never appear in that list.
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class AssignableRoleData extends OutputData`
- **Properties**:
  - `public string $slug`
  - `public string $name`
  - `public ?string $description`
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`slug`, `name`, `description`), in that order. Contains no database identifier or timestamps.

### 6.9 `Studeo\Identity\Data\PendingEmailData`
The DTO of the open email change of the signed-in user, carried by `UserData` as `pendingEmail` (`GET /api/identity/profile`). It is `null` there when the user has no open change.
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class PendingEmailData extends OutputData`
- **Properties**:
  - `public string $address` (the new address)
  - `public bool $confirmed` (whether the new address has been confirmed)
  - `public ?string $appliesAt` (ISO 8601 time at which the change applies; `null` until the change is confirmed)
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`address`, `confirmed`, `applies_at`), in that order.

### 6.10 `Studeo\Identity\Data\EmailChangeData`
The DTO of one applied email change in the history of a user (`GET /api/identity/admin/users/{user}/email-changes`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class EmailChangeData extends OutputData`
- **Properties**:
  - `public string $oldEmail`
  - `public string $newEmail`
  - `public string $changedAt` (ISO 8601 time at which the change was applied)
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`old_email`, `new_email`, `changed_at`), in that order.

---

### 6.11 `Studeo\Identity\Data\AdminUserListItemData`
One row of the administrator's user list (`GET /api/identity/admin/users`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class AdminUserListItemData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public string $name`
  - `public ?string $username` (`null` for a user who has no profile row)
  - `public string $email`
  - `public bool $emailVerified`
  - `public array $roles` (the slugs of the roles the user holds, in order)
  - `public string $status` (`'active'` or `'suspended'`)
  - `public string $invitationStatus` (`'none'`, `'pending'` or `'accepted'`)
  - `public ?string $createdAt` (ISO 8601)
  - `public AdminUserAbilitiesData $can`
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`email_verified`, `invitation_status`, `created_at`); `can` is an object.

### 6.12 `Studeo\Identity\Data\AdminUserAbilitiesData`
What the signed-in administrator may do to one listed user, from `UserManagementPolicy` through the Gate, so that a frontend need not repeat its rules.
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class AdminUserAbilitiesData extends OutputData`
- **Properties**:
  - `public bool $suspend` (the user is active and `identity.suspend-user` is held for them)
  - `public bool $reinstate` (the user is suspended and `identity.suspend-user` is held for them)
  - `public bool $delete` (`identity.delete-user`)
  - `public bool $changeEmail` (`identity.change-user-email`)
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`change_email`).

### 6.13 `Studeo\Identity\Data\TwoFactorData`
What the signed-in user may see of their own two-factor authentication (`ShowTwoFactorAction`).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class TwoFactorData extends OutputData`
- **Properties**:
  - `public bool $enabled` (the user has a secret)
  - `public bool $confirmed` (the secret was confirmed with a code)
  - `public ?string $qrCodeSvg`, `public ?string $qrCodeUrl` and `public ?string $secretKey` (given only while the secret is NOT confirmed; `null` otherwise)
  - `public array $recoveryCodes` (a `list<string>`, as long as the user has a secret; empty otherwise)
- **JSON Serialization**: `OutputData` maps property names to snake_case keys (`enabled`, `confirmed`, `qr_code_svg`, `qr_code_url`, `secret_key`, `recovery_codes`).

### 6.14 `Studeo\Identity\Contracts\AvatarStorage` and its data
Keeps the pictures that users upload as their avatar. Identity binds it to `Studeo\Identity\Services\ImagesAvatarStorage`, which writes through `studeo/images` with the preset named by the configuration key `identity.avatar.preset`; a host that wants another store rebinds the contract. The contract has five methods: `store(SplFileInfo): string` (re-encodes, writes and returns the string to keep; refuses a picture with `AvatarRejectedException`, whose message says why, and writes nothing then), `delete(string): void` (removes what `store` wrote and leaves any other value alone), `isStored(string): bool`, `present(?string): AvatarImageData` (the address and the `srcset` for the value of a profile, whichever kind it is) and `requirements(): AvatarRequirementsData`.
- `Studeo\Identity\Data\AvatarImageData` (`?string $url`, `?string $srcset`): an uploaded picture gives the address of its largest size and a `srcset` of every size; an https address gives itself and a null `srcset`; null gives two nulls.
- `Studeo\Identity\Data\AvatarRequirementsData` (`int $width`, `int $height`, `int $maxBytes`): the largest size that the store keeps and the most bytes it accepts, for a frontend that crops before it sends. The consumer sets them in the preset (`config/images.php`), and nothing here is read from a request; a frontend may crop to another size for a place of its own, and the store still writes the sizes of its preset and never upscales.
- `Studeo\Identity\Jobs\DeleteStoredAvatar`: the queued job that removes the files of a replaced, removed or deleted avatar. It carries only the string of the avatar, is dispatched after the transaction of the Action has committed, and is tried again when the disk fails. A queue connection must run for it (the `sync` connection runs it at once).

### 6.15 `Studeo\Identity\Data\AssignmentTargetData`
The DTO of the user whose roles an actor may change (`ShowAssignmentTargetAction`; no route).
- **Extends**: `Studeo\Identity\Support\OutputData`
- **Class Declaration**: `final readonly class AssignmentTargetData extends OutputData`
- **Properties**:
  - `public string $id`
  - `public string $name`
  - `public array $held`: slugs of the roles the user holds that the actor may see (see the Action).
  - `public array $assignable`: `AssignableRoleData` objects of the roles the actor may assign, sorted by slug.
- **JSON Serialization**: keys `id`, `name`, `held`, `assignable`.

## 7. Database Tables and Schema

Identity database tables are prefixed with `config('identity.table_prefix')` (default `identity_`). Table names are configurable via `config('identity.tables')`. Foreign keys supporting both integer and non-integer user keys are resolved dynamically. Native `enum()` columns are forbidden; string columns are used for all categorical fields.

### `identity_roles`
Stores system roles:
- `id` (`bigIncrements`): Primary key.
- `name` (`string`): Human-readable role name.
- `slug` (`string`, unique): Unique role slug (e.g. `admin`).
- `description` (`string`, nullable): Optional role description.
- `tier` (`string`, default `ordinary`): `global_admin`, `domain_admin` or `ordinary`. The owner is the role named by `identity.owner_role`, not a value. Several roles may have the tier `global_admin`.
- `domain` (`string`, nullable): A lower-case domain of the ability catalogue (the first segment of an ability, after an optional `app.`). A role of tier `domain_admin` has one. Every ability mapped to a role that has a domain belongs to that domain.
- `created_at`, `updated_at` (`timestamp`, nullable).

### `identity_role_user`
Pivot table linking users and assigned roles:
- `id` (`bigIncrements`): Primary key.
- `user_id` (`foreignId` or `uuid`/`ulid` matching user model key type).
- `role_id` (`foreignId`): Constrained to `identity_roles(id)` with `cascadeOnDelete()`.
- `created_at`, `updated_at` (`timestamp`, nullable).
- Unique index on `['user_id', 'role_id']`.

### `identity_role_ability`
Pivot table linking roles and assigned abilities:
- `id` (`bigIncrements`): Primary key.
- `role_id` (`foreignId`): Constrained to `identity_roles(id)` with `cascadeOnDelete()`.
- `ability` (`string`): Ability name identifier (maximum 255 characters).
- `created_at`, `updated_at` (`timestamp`, nullable).
- Unique index on `['role_id', 'ability']`.

### `identity_pending_email_changes`
Stores the requested email address changes of users and, once applied, their history:
- `id` (`bigIncrements`): Primary key.
- `user_id` (`foreignId` or `uuid`/`ulid` matching user model key type, indexed, not unique): Constrained to users table with `cascadeOnDelete()`.
- `new_email` (`string`): The requested address, stored trimmed and lower case; not unique.
- `old_email` (`string`): The account address when the change was requested.
- `requested_at` (`timestamp`): When the change was requested.
- `confirmed_at` (`timestamp`, nullable): When the owner of the new address confirmed it.
- `apply_after` (`timestamp`, nullable): The earliest moment the change becomes the account address.
- `applied_at` (`timestamp`, nullable, indexed): When the change became the account address; a row with a value is history.
- `created_at`, `updated_at` (`timestamp`, nullable).

### `identity_user_profiles`
Stores profile metadata, primary username, and invitation tracking:
- `id` (`bigIncrements`): Primary key.
- `user_id` (`foreignId` or `uuid`/`ulid` matching user model key type, unique): Constrained to users table with `cascadeOnDelete()`.
- `username` (`string`, unique): Primary username, stored in lower case and unique on the stored value.
- `bio` (`text`, nullable): User biography, stored as the user sent it. Identity does not filter or escape it; the frontend encodes it on output.
- `avatar` (`string`, nullable): the string that `AvatarStorage::store` returned for an uploaded picture (with the default store, the directory `{folder}/{ulid}-{width}-{width}` of `studeo/images`). The column is as long as that string needs, and no address of a user is kept in it: the profile update takes no avatar, and only `UpdateAvatarAction` writes the column (`RemoveAvatarAction` clears it). A value that the store did not write (an https address that an application or an earlier version wrote) is presented as an address as it is. `AvatarStorage::present` tells the two apart and every DTO shows the result under the name `avatar`, so no consumer reads the column.
- `phone` (`string`, nullable): User phone number.
- `timezone` (`string`, nullable): Timezone identifier.
- `username_changed_at` (`timestamp`, nullable): Timestamp of the most recent username change.
- `invited_at` (`timestamp`, nullable): Timestamp when the user was invited.
- `invitation_accepted_at` (`timestamp`, nullable): Timestamp when the invited user accepted the invitation by setting their password.
- `suspended_at` (`timestamp`, nullable): Timestamp when the user account was suspended.
- `password_unchecked_at` (`timestamp`, nullable): Timestamp when a password was saved while the breached-password check could not run (the service did not answer). Set by registration, administrator creation, password change and password reset; cleared when a later password is saved after the check answered. A host user without a profile gets one when this is set.
- `password_change_required_at` (`timestamp`, nullable): Timestamp when a re-check found the saved password breached. Cleared whenever a new password is saved.
- `created_at`, `updated_at` (`timestamp`, nullable).

### `identity_username_reservations`
Stores surrendered or deleted usernames to prevent impersonation:
- `id` (`bigIncrements`): Primary key.
- `username` (`string`, unique): Reserved username slug.
- `reserved_by_user_id` (`string|int`, nullable): User ID of the former owner. Unconstrained foreign key, ensuring user deletion does not purge the reservation.
- `reserved_until` (`timestamp`, index): Timestamp when the reservation expires.
- `created_at`, `updated_at` (`timestamp`, nullable).

### Dependency Tables
- **Host Users Table**: Untouched by Identity's migrations. Fortify publishes migrations adding `two_factor_secret`, `two_factor_recovery_codes`, and `two_factor_confirmed_at`.
- **Passkeys Table**: Published from `laravel/passkeys` with default table name `'passkeys'`, referencing the user model with cascading deletion.

---

## 8. Username Generation, Rules, and Reservations

### Generation
- Upon registration, Identity automatically generates a unique, random username.
- The generated username uses lower case ASCII letters, digits, hyphens, and underscores.
- Generated usernames are never derived from the user's name or email address.
- Uniqueness is enforced by the database unique index; collisions trigger automatic retry with a new random value.

### Validation Rules
- Usernames are stored in lower case; the validation pattern enforces lower case; uniqueness is evaluated on the stored lower case value across `identity_user_profiles` and active `identity_username_reservations`.
- Length bounded by `config('identity.username.min_length')` and `config('identity.username.max_length')`.
- Conforms to regular expression in `config('identity.username.pattern')`.
- Forbidden from matching any slug listed in `config('identity.username.reserved')`.

### Cooldown and Reservations
- Changing a username requires recent password or passkey confirmation.
- Users must observe a cooldown period (`config('identity.username.cooldown_days')`) between changes.
- Surrendered usernames are reserved in `identity_username_reservations` for `config('identity.username.reservation_days')`.
- A user may reclaim their own reserved username prior to reservation expiry; the cooldown period still applies.

---

## 9. Roles and Authorization

### The role hierarchy
Identity ranks the users it manages in four tiers. The rank of a user is the highest rank among the roles they hold; the one class that decides it is `Studeo\Identity\Models\RoleHierarchy`.

| Tier | Rank | Who | May appoint, create, manage | May not |
| --- | --- | --- | --- | --- |
| Owner | 3 | the one holder of the role `identity.owner_role` | Global Admins, Domain Admins, ordinary roles; every role and ability | give the role away except by the handover; delete their account; leave the role with no holder |
| Global Admin | 2 | a holder of a role of tier `global_admin`; appointed only by the Owner | Domain Admins, ordinary roles, users strictly below | touch the Owner; appoint, create or manage another Global Admin |
| Domain Admin | 1 | a holder of a role of tier `domain_admin` with a `domain` | assign and revoke the ordinary roles of their domain; pass every ability of their domain | define roles; suspend, delete or change the email of a user; touch a peer or another domain |
| Ordinary role | 0 | a role of tier `ordinary`, with an optional `domain` | | |

THE ONE RULE: an actor manages a user only when the highest rank of the target is strictly below the actor's; a peer is never managed. `RoleHierarchy::manages` states it; `RoleHierarchy::mayReach` adds that the Owner reaches every user, themselves included, for the reading and the assignment of roles (the Owner has no peer). Role definition (create, edit, delete, map abilities) is for the Owner and the Global Admin, and only for a role of a tier below their own: a Global Admin does not define a role of tier `global_admin` (`RoleHierarchy::mayDefine`, `ensureMayDefine`, over the present tier of the role and the new one).

Who may give a role (`Role::assignableBy`, the one place of the table; `RoleAssignmentPolicy` and `ListAssignableRolesAction` read it):

| Role given | Who |
| --- | --- |
| The owner role | nobody (the handover only; the Gate lets the Owner ask, the route and `EnsureRoleIsAssignable` refuse it) |
| A role of tier `global_admin` | the Owner |
| A role of tier `domain_admin` | the Owner, a Global Admin |
| An ordinary role of domain X | the Owner, a Global Admin, a Domain Admin of X |
| An ordinary role with no domain | the Owner, a Global Admin |

Domains come from the abilities, never typed. The domain of an ability is the first segment after an optional `app.`, when another segment follows (`AbilityDomain::of`): `forum.channel.create` and `app.forum.export` are of the domain `forum`; `app` and `identity` are no domains. A role's `domain` must be the domain of at least one ability in the catalogue (`AbilityCatalogue::domains`; an unknown one throws `UnknownRoleDomainException`, HTTP 422 under `domain`). A role with a domain maps only abilities of that domain (`AbilityNotMappableException::outsideDomain`), checked when abilities are mapped (`MapRoleAbilityAction`, `SyncRoleAbilitiesAction`, `DefineRolesAction`) and when the domain is set (`UpdateRoleAction`, `DefineRolesAction`). A role of tier `domain_admin` must have a domain (a `ValidationException` under `domain`). A role with no domain maps any ability.

The authority of the tiers over abilities (`AbilityBypass`): see "Authorisation Bypass". The second factor of the tiers: see `require_second_factor`. A ban in a domain package is not a suspension: Identity stores no ban, and a package checks its own ban in its Actions or middleware before it calls the Gate, because a mapped or bypassed ability answers true and skips policies.

### Role Management
- Roles are assigned, revoked, and checked strictly by slug.
- Missing roles are never created implicitly; looking up or assigning an unseeded role slug throws `Studeo\Identity\Exceptions\RoleNotFoundException`.
- Roles are managed programmatically via:
  - `Studeo\Identity\Actions\AssignRoleAction`: `__invoke(Authenticatable $actor, Model $user, string $slug): void`, authorized by `identity.assign-role` for the target user and the role slug.
  - `Studeo\Identity\Actions\RevokeRoleAction`: `__invoke(Authenticatable $actor, Model $user, string $slug): void`, authorized by `identity.assign-role` for the target user and the role slug.
  - `Studeo\Identity\Actions\SyncRolesAction`: `__invoke(Authenticatable $actor, Model $user, array $slugs): void`, authorized by `identity.manage-roles`, for a user the actor reaches and roles of `Role::assignableBy`, otherwise an `AuthorizationException`.
- `AssignRoleAction` and `RevokeRoleAction` are authorized by the Gate ability `identity.assign-role` for the target user and the role slug. `SyncRolesAction` stays for the administrator group (`identity.manage-roles`: the Owner and a Global Admin, see "The role hierarchy").
- Role synchronization (`SyncRolesAction`) operates over the roles other than the owner role only: it leaves the owner role alone and refuses to add the owner role when the user does not already hold it, throwing `Studeo\Identity\Exceptions\OwnerRoleException`.
- Revoking the owner role from its sole remaining holder is refused, throwing `Studeo\Identity\Exceptions\LastOwnerException`.
- When an operation results in no change (such as assigning a role the user already holds, revoking a role the user does not hold, or retaining roles during sync), no events are dispatched.
- The `HasRoles` trait on `App\Models\User` provides `$user->hasRole(string $slug): bool`. The slug is trimmed and lower-cased before it is compared.

### Administrative Actions
- `Studeo\Identity\Actions\AdministratorExistsAction`: `#[PublicAction('Tells whether the first administrator exists before anyone is signed in.')]`, `__invoke(): bool`. Evaluates whether the role configured by `identity.owner_role` exists and has at least one assigned user. Throws `InvalidArgumentException` naming the key if `identity.owner_role` is not a non-empty string. Returns false if the role does not exist.
- `Studeo\Identity\Actions\CreateUserAction`: Authenticated action invoked as `__invoke(Authenticatable $actor, CreateUserInput $input): Model`. Authorized by Gate ability `identity.manage-roles`. Checks that Fortify's `reset-passwords` feature is enabled (otherwise throwing `InvitationsUnavailableException`), normalizes name and email, validates required fields, unique email, and non-empty string role slugs, and verifies that no slug is the owner role (throwing `OwnerRoleException`), all slugs exist (throwing `RoleNotFoundException`) and every role is one that the actor may give (`Role::assignableBy`, otherwise an `AuthorizationException`) before creating any records. Within a single transaction, creates the host user with a random unusable password (`Hash::make(Str::random(64))`), allocates a profile with `invited_at = now()`, and attaches the roles. Post-commit, creates a broker reset token via `Password::createToken($user)`, queues `UserInvitationNotification` to the user, and dispatches `UserInvited($userId, $inviterId, false)`. Returns the user.
- `Studeo\Identity\Actions\ResendInvitationAction`: Authenticated action invoked as `__invoke(Authenticatable $actor, Model $user): void`. Authorized by Gate ability `identity.manage-roles`. Checks that Fortify's `reset-passwords` feature is enabled (otherwise throwing `InvitationsUnavailableException`), and verifies that the user profile has `invited_at` set and `invitation_accepted_at` null (otherwise throwing `InvitationNotPendingException`). Generates a fresh password broker reset token, sends `UserInvitationNotification`, updates `invited_at = now()`, and dispatches `UserInvited($userId, $inviterId, true)`. Throws a `ValidationException` under `user` when the profile is suspended.
- `Studeo\Identity\Actions\CreateAdminAction`: `#[PublicAction('Creates the first administrator from the console command or the seeder, where nobody is signed in.')]`, `__invoke(CreateAdminInput $input): Model`. Checks in order: (1) throws `AdministratorExistsException` if `AdministratorExistsAction` is true; (2) verifies that the role configured by `identity.owner_role` exists, throwing `RoleNotFoundException` if missing; (3) normalizes and validates name, unique email, and password complexity rules; (4) within a single transaction, creates the host user with hashed password, allocates a profile (without `invited_at`), and attaches the admin role; (5) dispatches `UserRoleAssigned($user, $adminSlug)`. Returns the created administrator. Does not send an invitation. Marks the email address verified when the user model implements `MustVerifyEmail`: the operator typed the address at the console or in the seeder, and nobody can follow a link before the first sign-in.
- `Studeo\Identity\Actions\CreateRoleAction`: `final`, `__invoke(Authenticatable $actor, CreateRoleInput $input): Role`. Authorized by Gate ability `identity.manage-roles`. Normalizes name (trimmed), slug (trimmed and lower-cased), and description (trimmed, empty string normalized to null). Refuses the slug of the owner role (`identity.owner_role`), throwing `OwnerRoleDefinitionException`, and a tier that the actor may not define (`AuthorizationException`: a Global Admin does not define the tier `global_admin`). Validates the tier (`global_admin`, `domain_admin` or `ordinary`, the default) and the domain (format), a role of tier `domain_admin` having one and the domain being one of the catalogue (`UnknownRoleDomainException`). Validates name (required, string, max 255), slug (required, string, min 2, max 64, regex `/^[a-z0-9]+(-[a-z0-9]+)*$/`, unique), and description (nullable, string, max 255), throwing `ValidationException` on failure. Creates and returns the role, and dispatches `RoleCreated` post-creation.
- `Studeo\Identity\Actions\UpdateRoleAction`: `final`, `__invoke(Authenticatable $actor, Role $role, UpdateRoleInput $input): Role`. Authorized by Gate ability `identity.manage-roles`. Refuses the owner role slug (`identity.owner_role`), throwing `OwnerRoleDefinitionException`. Normalizes and validates name and description, throwing `ValidationException` on failure. Refuses (`AuthorizationException`) a role whose present tier, or whose new tier, the actor may not define. Validates the tier and the domain as `CreateRoleAction` does, and refuses a domain that does not fit every ability the role maps (`AbilityNotMappableException::outsideDomain`). Updates the name, the description, and the tier and the domain when the input names them, leaving the slug unchanged, dispatches `RoleUpdated`, and returns the updated role.
- `Studeo\Identity\Actions\DeleteRoleAction`: `final`, `__invoke(Authenticatable $actor, Role $role): void`. Authorized by Gate ability `identity.manage-roles`. Refuses (`AuthorizationException`) a role whose tier the actor may not define. Within a database transaction: locks the role row by key with `lockForUpdate()`, throwing `RoleNotFoundException` if missing; refuses the slug of the owner role (`identity.owner_role`), throwing `OwnerRoleDefinitionException`; refuses the default role (`identity.default_role`), throwing `RoleInUseException::isDefaultRole`; refuses a role held by any user, throwing `RoleInUseException::hasHolders`; and deletes the role. Post-commit, dispatches `RoleDeleted`.
- `Studeo\Identity\Actions\HandOverAdministratorAction`: `final`, `__invoke(Authenticatable $actor, Model $target): void`. Guards that the actor is an Eloquent model (throwing `InvalidArgumentException`), reads `identity.owner_role` (throwing `InvalidArgumentException` naming the key if not a non-empty string). Within a database transaction: locks the role row by slug with `lockForUpdate()` (throwing `RoleNotFoundException` if missing); authorizes `Gate::forUser($actor)->authorize('identity.manage-roles')` inside the transaction after the lock; verifies in order that the target is not the actor (`ValidationException` `"You already hold the administrator role."`), the target does not already hold the role (`ValidationException` `"The user already holds the administrator role."`), the target's `email_verified_at` is not null (`ValidationException` `"The user has not verified their email address."`), and the target has no suspended profile (`UserProfile::isUserSuspended`, `ValidationException` `"The user is suspended."`) under field `user`; attaches the target to the role and detaches the actor. Post-commit, dispatches `UserRoleRevoked`, `UserRoleAssigned`, and `AdministratorHandedOver`, and sends `AdministratorRoleReceivedNotification` to the target and `AdministratorRoleHandedOverNotification` to the actor via `Notification::send`.
- `Studeo\Identity\Actions\MapRoleAbilityAction`: `final`, `__invoke(Authenticatable $actor, Role $role, string $ability): void`. Authorized by Gate ability `identity.manage-roles`. The tier of the role must be one the actor may define (`AuthorizationException`). For a role with a domain every ability must belong to it (`AbilityNotMappableException::outsideDomain`). Checks in order: (1) authorizes actor; (2) refuses the owner role (`identity.owner_role`), throwing `OwnerRoleDefinitionException`; (3) refuses a reserved ability, throwing `AbilityNotMappableException::reserved`, then an ability not in `AbilityCatalogue`, throwing `AbilityNotMappableException::unknown`; (4) within a database transaction, locks the role row by key with `lockForUpdate()`, skipping creation if the pair is already stored, otherwise inserting the row; (5) post-commit, dispatches `RoleAbilitiesMapped` with `$attached = [$ability]` only when a row was inserted.
- `Studeo\Identity\Actions\UnmapRoleAbilityAction`: `final`, `__invoke(Authenticatable $actor, Role $role, string $ability): void`. Authorized by Gate ability `identity.manage-roles`. The tier of the role must be one the actor may define (`AuthorizationException`). Checks in order: (1) authorizes actor; (2) refuses the owner role (`identity.owner_role`), throwing `OwnerRoleDefinitionException`; (3) within a database transaction, locks the role row by key with `lockForUpdate()` and deletes the stored row for that pair, whether the ability is currently in the catalogue or not; (4) post-commit, dispatches `RoleAbilitiesMapped` with `$detached = [$ability]` only when a row was deleted.
- `Studeo\Identity\Actions\SyncRoleAbilitiesAction`: `final`, `__invoke(Authenticatable $actor, Role $role, array $abilities): void`. Authorized by Gate ability `identity.manage-roles`. The tier of the role must be one the actor may define (`AuthorizationException`). For a role with a domain every ability must belong to it (`AbilityNotMappableException::outsideDomain`). Checks in order: (1) authorizes actor; (2) refuses the owner role (`identity.owner_role`), throwing `OwnerRoleDefinitionException`; (3) validates the list of abilities before writing anything, merging duplicates and refusing on the first reserved ability (`AbilityNotMappableException::reserved`) or unknown ability (`AbilityNotMappableException::unknown`); (4) within a database transaction, locks the role row by key with `lockForUpdate()`, reads the stored list, inserts missing pairs and deletes stored pairs not in the list; (5) post-commit, dispatches a single `RoleAbilitiesMapped` event with attached and detached lists only when at least one ability was attached or detached.
- `Studeo\Identity\Actions\DefineRolesAction`: `#[PublicAction('Defines the initial roles and their abilities from a seeder, where nobody is signed in.')]`, `__invoke(array $definitions): void`. Takes `list<RoleDefinitionInput>` without an actor or Gate authorization. Evaluates entries in order: (1) normalizes each entry (trims name, trims and lower-cases slug, trims description with empty strings becoming null); (2) refuses the entire run before writing anything on the first entry breaking a rule: the slug of the owner role (`OwnerRoleDefinitionException`), a tier that is none of the three or a role of tier `domain_admin` without a domain (`ValidationException`), an unknown domain (`UnknownRoleDomainException`), an ability that is not of the domain of the role (`AbilityNotMappableException::outsideDomain`), a name, slug, or description violating `RoleRules` (`ValidationException` keyed by position and field, such as `roles.0.slug`), a duplicate slug in the list (`ValidationException` on `roles.N.slug`), or an ability reserved by Identity (`AbilityNotMappableException::reserved`) or missing from the catalogue (`AbilityNotMappableException::unknown`); (3) within a single database transaction, finds each role by slug, creates it when missing or updates its name and description, and synchronizes its stored abilities (attaching missing pairs and detaching omitted pairs); (4) dispatches no role events.
- `Studeo\Identity\Actions\ListRolesAction`: `final`, `__invoke(Authenticatable $actor): array`. Authorized by Gate ability `identity.manage-roles`. Reads all roles ordered by slug with their abilities eager-loaded in a single query, maps each role to `RoleData` via `ShowRoleAction`, and returns the list of `RoleData` objects.
- `Studeo\Identity\Actions\ShowRoleAction`: `final`, `__invoke(Authenticatable $actor, Role $role): RoleData`. Authorized by Gate ability `identity.manage-roles`. Ensures the role's abilities relation is loaded, evaluates whether the role is the owner role (`identity.owner_role`) for the `owner` flag, reads its tier and domain, sorts the mapped abilities in ascending order, counts the holders of the role (the list loads the counts of every role in one query), and returns a `RoleData` object.
- `Studeo\Identity\Actions\ListAbilitiesAction`: `final`, `__invoke(Authenticatable $actor): array`. Authorized by Gate ability `identity.manage-roles`. Returns the sorted list of all registered ability strings from `AbilityCatalogue`.
- `Studeo\Identity\Actions\ListAssignableRolesAction`: `final`, `__invoke(Authenticatable $actor): array`. Authorized by Gate ability `identity.list-assignable-roles`. Returns a list of `AssignableRoleData` objects, sorted by slug, of the roles the actor is permitted to assign. Returns the roles of the `assignableBy` scope, by the table of "The role hierarchy": the Owner every role but the owner role, a Global Admin the roles of tier `domain_admin` and `ordinary`, a Domain Admin the ordinary roles of their domains, anyone else none.
- `Studeo\Identity\Actions\ShowAssignmentTargetAction`: `final`, `__invoke(Authenticatable $actor, Model $user): AssignmentTargetData`. Authorized by Gate ability `identity.show-assignment-target` for the target. Returns the id and name of the user, the roles of `ListAssignableRolesAction` for the actor (`assignable`) and the slugs of the roles the user holds (`held`). `held` lists every role the user holds, the owner role included, so that a screen can show it without offering it, to the Owner and a Global Admin; a Domain Admin sees only the held roles that they could give. It adds no route.
- `Studeo\Identity\Actions\SuspendUserAction`: `final`, `__invoke(Authenticatable $actor, Model $target, ?string $reason = null): void`. Authorized by Gate ability `identity.suspend-user`. The optional reason is trimmed, validated by `ManagementReason` not to exceed 500 characters (throwing `ValidationException` under `reason`), and retained only in the event and the queued notification. Within a database transaction, locks the target's profile with `lockForUpdate()`; if no profile exists, allocates one first via `UserProfileAllocator` and locks it. Refuses if the profile is already suspended, throwing `ValidationException` under `user` (`"The user is already suspended."`). Sets `suspended_at = now()` and saves, ends the active sessions when the `database` session driver is configured, clears the user's remember-me token, and deletes the user's password reset token (a store that is a table is skipped when the table does not exist) and the user's open email change; on other session drivers the middleware is what ends a suspended user's access. Post-commit, dispatches `UserSuspended($userId, $actorId, $reason)` and sends queued `UserSuspendedNotification($reason)` to the target.
- `Studeo\Identity\Actions\ReinstateUserAction`: `final`, `__invoke(Authenticatable $actor, Model $target, ?string $reason = null): void`. Authorized by Gate ability `identity.suspend-user`. The optional reason is trimmed, validated by `ManagementReason` not to exceed 500 characters (throwing `ValidationException` under `reason`), and retained only in the event and the queued notification. Within a database transaction, locks the target's profile with `lockForUpdate()`. Refuses if the user has no profile or is not suspended, throwing `ValidationException` under `user` (`"The user is not suspended."`). Sets `suspended_at = null` and saves. Post-commit, dispatches `UserReinstated($userId, $actorId, $reason)` and sends queued `UserReinstatedNotification($reason)` to the target.
- `Studeo\Identity\Actions\DeleteUserAction`: `final`, `__invoke(Authenticatable $actor, Model $target, ?string $reason = null): void`. Authorized by Gate ability `identity.delete-user`. The optional reason is trimmed, validated by `ManagementReason` not to exceed 500 characters (throwing `ValidationException` under `reason`), and retained only in the event and the queued notification. Reads the target's email address prior to deletion (`$target->getAttribute('email')`), using it only when non-empty. Within a database transaction, locks each role held by the target that is the owner role with `lockForUpdate()`, refusing deletion if the target is the sole remaining holder by throwing `LastOwnerException`; ends active sessions when the `database` session driver is configured; deletes the password reset token of the user (skipped when the token table does not exist); and deletes the host user model (`$target->delete()`), relying on foreign key cascades to remove the profile, role pivots, and passkeys; on other session drivers the middleware is what ends a suspended user's access. Post-commit, dispatches `UserDeleted($userId, $actorId, $userEmail, $reason)` and, when the email address was present, sends queued `UserDeletedNotification($reason)` on demand to the recorded address.
- `Studeo\Identity\Actions\ChangeUserEmailAction`: `final`, `__invoke(Authenticatable $actor, Model $target, string $email): void`. Authorized by Gate ability `identity.change-user-email`. Normalizes the address with `EmailRules::normalize` and validates it with `EmailRules::forUser` under the key `email` (`ValidationException`), and refuses an address equal to the current one (`"The email address is unchanged."`). Within a database transaction, locks the user row with `lockForUpdate()`, ends the sessions, clears the remember-me token and deletes the password reset token (before the address changes, because the token is keyed by the address), writes the address with `email_verified_at` cleared, deletes the open email change and writes an applied history row. Post-commit, sends the verification mail to the new address when the model implements `MustVerifyEmail`, queues `EmailChangedByAdministratorNotification($oldEmail, $newEmail)` to both addresses and dispatches `UserEmailChangedByAdministrator($userId, $actorId, $oldEmail, $newEmail)`.
- `Studeo\Identity\Actions\ListEmailChangesAction`: `final`, `__invoke(Authenticatable $actor, Model $user): array`, returning a `list<EmailChangeData>`. Authorized by Gate ability `identity.change-user-email`. Lists the applied rows of `identity_pending_email_changes` of the user, ordered by `applied_at` descending and then by `id` descending; the open change is not listed.
- `Studeo\Identity\Actions\ListUsersAction`: `final`, `__invoke(Authenticatable $actor, UserListInput $input): LengthAwarePaginator`, whose items are `AdminUserListItemData`. Authorized by Gate ability `identity.manage-roles` before anything else. Checks the values of the input with `UserListRules` (unknown values are a validation error under the parameter), builds the query with `UserListQuery` on the configured user model joined to the profile table, and describes the page: the profiles in one query, the roles in one query (`Role::preloadFor`, also for the signed-in user, so that the policy checks behind `can` ask nothing more). `UserListInput` is built by `fromValidated` from the keys `page`, `per_page`, `sort`, `status`, `invitation`, `role` and `q`.
- `Studeo\Identity\Actions\UpdateUsernameAction`: `__invoke(Authenticatable $actor, Model $user, string $username): void`, authorised by `identity.update-profile`; normalizes and validates the username, refuses it inside the cooldown or when it is taken or reserved by another user, allows reclaiming the user's own unexpired reservation (the cooldown still applies), deletes the reclaimed reservation, reserves the surrendered username and dispatches `UsernameChanged`.
- `Studeo\Identity\Actions\UpdateProfileAction`: `__invoke(Authenticatable&Model $actor, Authenticatable&Model $user, UpdateProfileInput $input): void`, authorised by `identity.update-profile`; validates the provided fields before writing and throws `ValidationException`, ensures the profile exists, updates changed fields under `lockForUpdate()`, and dispatches `UserProfileUpdated` when any field changed.
- `Studeo\Identity\Actions\ShowProfileAction`: `__invoke(Authenticatable $actor, Model $user): UserData`, authorised by `identity.update-profile`; builds the account state of the signed-in user (profile fields, email verification, two-factor and passkey flags, role slugs) and never a secret.
- `Studeo\Identity\Actions\ListUserSessionsAction`: `__invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): array`, authorised by `identity.update-profile`; throws `UnsupportedSessionDriverException` unless the session driver is `database`; returns at most one hundred `SessionData` objects of the user, newest activity first, with the session id hashed and the session whose raw id equals `$currentSessionId` marked as the current device.
- `Studeo\Identity\Actions\LogoutOtherSessionsAction`: `__invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): void`, authorised by `identity.update-profile`; throws `UnsupportedSessionDriverException` unless the session driver is `database`; in one transaction deletes the session rows of the user other than `$currentSessionId` (all of them when it is null) and clears the remember-me token; after the commit dispatches `OtherDevicesLoggedOut`.
- `Studeo\Identity\Actions\DeleteAccountAction`: `__invoke(Authenticatable $actor, Model $user): void`, authorised by `identity.update-profile`; deletes the user's own account as described in section 11 and dispatches `UserDeleted` after the commit.
- `Studeo\Identity\Actions\ShowTwoFactorAction`: `__invoke(Authenticatable $actor, Model $user): TwoFactorData`, authorised by `identity.update-profile`; the QR code and the secret key only while the secret is not confirmed, the recovery codes as long as there is a secret.
- `Studeo\Identity\Actions\EnableTwoFactorAction`: `__invoke(Authenticatable $actor, Model $user, bool $force = false): void`, authorised by `identity.update-profile`; makes a secret and recovery codes that are not confirmed; `$force` replaces an unconfirmed secret and is ignored for a confirmed one; starts the confirmation again in the session.
- `Studeo\Identity\Actions\ConfirmTwoFactorAction`: `__invoke(Authenticatable $actor, Model $user, string $code): void`, authorised by `identity.update-profile`; a wrong, expired or used code throws a `ValidationException` under `code` in the error bag `confirmTwoFactorAuthentication`.
- `Studeo\Identity\Actions\DisableTwoFactorAction`: `__invoke(Authenticatable $actor, Model $user): void`, authorised by `identity.update-profile`; clears the secret, the recovery codes and the confirmation.
- `Studeo\Identity\Actions\RegenerateRecoveryCodesAction`: `__invoke(Authenticatable $actor, Model $user): void`, authorised by `identity.update-profile`; replaces the recovery codes.
- `Studeo\Identity\Actions\ListPasskeysAction`: `__invoke(Authenticatable $actor, Model $user): array` of `PasskeyData`, authorised by `identity.update-profile`; the passkeys of the user, oldest first.
- `Studeo\Identity\Actions\DeletePasskeyAction`: `__invoke(Authenticatable $actor, Model $user, string $passkeyId): void`, authorised by `identity.update-profile`; removes one passkey of the user through the Action of Laravel Passkeys; throws `ModelNotFoundException` for a passkey that does not exist or belongs to someone else. The list route and `passkey.destroy` call these Actions (the answers are unchanged); the screen `account.passkeys.index` now requires the password confirmation, because registering and removing a passkey do.
- The routes of two-factor authentication (section 4.5) call these Actions. The Actions do not ask for the password confirmation and do not throttle: the routes do both with middleware, and a frontend that does not pass the routes asks for the confirmation itself and takes an attempt from the same named limiter with `Studeo\Identity\Support\ActionLimit::consume(string $logicalName)` (`two_factor` for the confirmation of the secret, `sensitive` for the others).
- These actions are `final` with a single public method `__invoke`, and normalize email addresses where appropriate (`trim(strtolower($email))`). The owner role is granted over HTTP only by the handover of the global administrator. A role slug that an action or an administrative role route receives from outside (assign, revoke, sync, invitation, and the slug in the path) is trimmed and lower-cased before it is compared, looked up, refused as the owner role or put into an event or an exception. The role definition and ability mapping actions (`CreateRoleAction`, `UpdateRoleAction`, `DeleteRoleAction`, `SyncRoleAbilitiesAction`) are exposed over HTTP exclusively through the four administrative write routes (`POST /api/identity/admin/roles`, `PATCH /api/identity/admin/roles/{role}`, `DELETE /api/identity/admin/roles/{role}`, and `PUT /api/identity/admin/roles/{role}/abilities`).

### Ability Catalogue and Registry
- Application abilities are registered by consumers in their own service providers via `Studeo\Identity\Support\AbilityRegistry` by providing a string array or a closure returning an array.
- The registry validates ability names immediately when registered as an array, and defers validation of closure return values until the catalogue is resolved.
- Valid ability names must start with a lowercase letter or digit, contain only lowercase letters, digits, dots, underscores, hyphens, and colons, and be at most 255 characters.
- Any ability name beginning with `identity.` is reserved and refused with `InvalidArgumentException`.
- `Studeo\Identity\Support\AbilityCatalogue` resolves and caches the sorted, unique list of abilities lazily once for the lifetime of a request.
- Closures providing abilities must not query `AbilityCatalogue` while it is being built; attempting to do so throws `LogicException`.
- If a closure does not return an array of valid, non-reserved ability names, `AbilityCatalogue` fails closed and throws `InvalidArgumentException`.

### Route Authorization
- Routes may be protected using the `role` middleware: `middleware('role:<slug>')`. When multiple slugs are listed (e.g. `role:author,editor`), access is permitted if the user holds any one of the listed roles (any-of).
- Unauthenticated guest requests receive an HTTP 401 Unauthorized response (`AuthenticationException`).
- Authenticated users lacking the required role receive an HTTP 403 Forbidden response.
- Declaring the `role` middleware without a role slug or with an empty slug throws `InvalidArgumentException` showing usage `role:<slug>`.
- The Gate ability `identity.has-role` evaluates whether an authenticatable Eloquent model actor holds a given non-empty role slug.
- The Gate ability `identity.assign-role` authorizes assigning or revoking a role for a target user: the Owner holds it for any role (the route refuses the owner role) and any user; a Global Admin and a Domain Admin hold it for the roles of `Role::assignableBy` and a user strictly below them; nobody else holds it. `SyncRolesAction` stays for the administrator group.
- The Gate abilities `identity.suspend-user` and `identity.delete-user` authorize user management: the Owner and a Global Admin, over a user whose rank is strictly below theirs (`RoleHierarchy::manages`), never about oneself; held by nobody else and not mappable to a role. The Gate ability `identity.change-user-email` follows the same rules and also authorizes the read of the email change history.
- The administrative user management routes are authorized by their respective abilities: `POST /api/identity/admin/users/{user}/suspension` and `POST /api/identity/admin/users/{user}/reinstatement` require `identity.suspend-user`; `DELETE /api/identity/admin/users/{user}` requires `identity.delete-user`; `PUT /api/identity/admin/users/{user}/email` and `GET /api/identity/admin/users/{user}/email-changes` require `identity.change-user-email`.
- `GET /api/identity/admin/users` is for the administrator group, the Owner and a Global Admin (`identity.admin`, and `identity.manage-roles` in `ListUsersAction`); the `can` flags of its rows come from `identity.suspend-user`, `identity.delete-user` and `identity.change-user-email`.
- The policies read the roles of a user through `Role::slugsHeldBy`, which uses the roles kept on the model by `Role::preloadFor` when there are any and asks the database otherwise; a role granted after a preload is not seen by the preloaded model.
- The role assignment routes (`PUT /api/identity/users/{user}/roles/{role}`, `DELETE /api/identity/users/{user}/roles/{role}`, and `GET /api/identity/assignable-roles`) are open to any signed-in user (a Domain Admin included), decide by `identity.assign-role` for assignments and `identity.list-assignable-roles` for the role listing.
- The Gate ability `identity.show-assignment-target` authorizes reading the user whose roles an actor may change (`RoleAssignmentPolicy::showAssignmentTarget`, target: the user): held by the Owner for any user, themselves included, by a Global Admin and a Domain Admin for a user strictly below them, and by nobody else. It is never decided by the bypass and cannot be mapped to a role. Reading never changes a role: `identity.assign-role` still decides each assignment.
- The Gate ability `identity.list-assignable-roles` authorizes listing assignable roles: held by any signed-in user who is an Eloquent model, has no target, is never decided by the bypass, and cannot be mapped to a role.
- The Gate ability `identity.update-profile` authorizes self-service profile updates (`UserAccountPolicy::updateProfile`): held by a signed-in user acting on their own model instance, never opened by the bypass, and cannot be mapped to a role.

### Database Seeders
- `Studeo\Identity\Database\Seeders\IdentityRolesSeeder`: Located in `database/seeders/`. Idempotent database seeder creating the configured administrator role (`config('identity.owner_role')`) and, when configured, the default role (`config('identity.default_role')`). Existing roles are untouched and retain their existing names. Refuses a missing or non-string administrator role with `InvalidArgumentException`.

### Seeding the Initial Roles
- A consumer defines application roles and their initial abilities by extending `Studeo\Identity\Database\Seeders\RoleDefinitionsSeeder` and implementing its `roles(): array` method.
- The seeder returns a list of role definition arrays:
```php
protected function roles(): array
{
    return [
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'description' => 'Can edit and manage content',
            'abilities' => ['forum.topics.pin', 'forum.topics.move'],
        ],
    ];
}
```
- The seeder delegates execution to `DefineRolesAction`, applying the same name, slug, and description validation rules as the administrative HTTP routes via `RoleRules`.
- The entire run is validated upfront and refused before any record is written if any entry violates a validation rule, names a reserved or duplicate slug, or references an unknown or reserved ability.
- The operation is idempotent: seeding the same role definitions repeatedly introduces no duplicate records or state changes.
- Seeding dispatches no lifecycle events and requires no signed-in user.
- Roles created directly through Eloquent models remain possible but bypass Identity validation and ability constraints.

### Default Role at Registration
- When `config('identity.default_role')` is configured, newly registered users automatically receive the specified role upon registration, and `UserRoleAssigned` is dispatched after transaction commit.
- If `default_role` names the owner role (`config('identity.owner_role')`), registration is refused and throws `Studeo\Identity\Exceptions\OwnerDefaultRoleException` without creating a user or profile.
- If `default_role` names a nonexistent role slug, registration is refused and throws `Studeo\Identity\Exceptions\RoleNotFoundException`, rolling back user and profile creation.
- When `default_role` is null, newly registered users receive no role.
- Any role field submitted in a registration payload is ignored.

### Authorisation Bypass
- Identity registers a single authorization bypass that intercepts ability evaluations:
  - An ability beginning with `identity.` (evaluated case-insensitively) is never opened by the bypass, leaving Identity's own abilities to their respective policies.
  - A user who is not an Eloquent model receives no opinion (`null`).
  - The Owner and a Global Admin (a holder of the owner role or of a role of tier `global_admin`) pass every other ability, whether defined or not.
  - A Domain Admin (a holder of a role of tier `domain_admin` with a domain) passes every ability of that domain in both spellings (`forum.channel.create` and `app.forum.export` for `forum`), whether the catalogue and a mapping know it or not, and never an `identity.` ability.
  - Any other user passes an ability when a role held by the user maps that ability and the ability is present in the registered catalogue. A mapped ability is unconditional; domain ownership checks remain within consumer policies.
  - Otherwise, the bypass returns `null` (never `false`), allowing application gate definitions and policies to decide.
  - The bypass never invokes the `identity.has-role` ability to determine administrator status.
- Authority evaluations and mapped abilities are cached in memory for the duration of the request, keyed by user identifier.
- The bypass invalidates cached authority upon six lifecycle events: `UserRoleAssigned`, `UserRoleRevoked`, `AdministratorHandedOver`, `RoleAbilitiesMapped`, `RoleUpdated` and `RoleDeleted`.
- Changes written without Identity's Actions (such as direct database modifications or seeders) are not observed until the subsequent request.

---

## 10. Sessions Management

- **Database Session Tracking**: Endpoints `GET /api/identity/sessions` and `POST /api/identity/sessions/logout-others` provide inspection and termination of active sessions. These endpoints require the application to use the `database` session driver.
- **Other Session Drivers**: `ListUserSessionsAction` and `LogoutOtherSessionsAction` throw `Studeo\Identity\Exceptions\UnsupportedSessionDriverException` when the session driver is not `database`; the routes answer HTTP 501 with its message. Logging out other devices also clears the remember-me token, so the current device signs in again when its session ends.
- **Automated Device Invalidation**: Automated invalidation of other devices upon password update or password reset operates through `Illuminate\Session\Middleware\AuthenticateSession`. The middleware compares the password hash stored in the session against the database on each request, invalidating sessions with outdated hashes across all session drivers.

---

## 11. Immediate Account Deletion

- Account deletion (`DELETE /api/identity/account`) executes immediately without a soft-delete grace period.
- Requires recent password or passkey confirmation.
- Runs inside a single database transaction (`Studeo\Identity\Actions\DeleteAccountAction`, authorised by `identity.update-profile`):
  1. Verifies, with a row-level lock (`lockForUpdate`) on the role rows, that the user is not the last remaining holder of the owner role (`config('identity.owner_role')`). If they are, deletion aborts with `Studeo\Identity\Exceptions\LastOwnerException`, which the route answers with HTTP 422 under `user`.
  2. Dispatches `DeletingAccount($user)`. Any listener can veto deletion by calling `$event->veto(string $reason)`; the first reason is kept, the Action throws `Studeo\Identity\Exceptions\AccountDeletionVetoedException`, the route answers HTTP 422 under `user` with that reason, and nothing is deleted.
  3. Reserves the username in `identity_username_reservations` for `username.reservation_days` (nothing when the user has no profile row).
  4. Deletes the sessions from the `sessions` table (if the database driver is configured), and deletes the password reset token of the user (skipped when the token table does not exist).
  5. Deletes the host user model; the profile, the role pivots and the passkeys are removed by foreign key cascades.
- After the commit it dispatches `UserDeleted` (the user is the actor, the reason is null) and queues `UserDeletedNotification` in its own-deletion form to the address read before the deletion: the mail says that the account was deleted at the user's own request, tells the user whom to contact if they did not ask for it, and never shows a reason.
- The route then signs the guard out, invalidates the session and regenerates the CSRF token, or redirects to `fortify.home` for a request that does not ask for JSON.

---

## 12. Security Invariants: Timing, Enumeration, and Throttling

### Address Enumeration Defenses
- **Login**: Returns identical validation error messages under `login_identifier` for nonexistent accounts and incorrect passwords. When an account does not exist, `AuthenticateUserAction` computes a dummy hash verification using the configured hasher to ensure uniform execution timing.
- **Forgot Password**: Returns an identical HTTP 200 response (`passwords.sent`) whether an address exists or not. A suspended user's address gets the same response.
- **Reset Password**: An unknown email address is reported as an invalid token error (`passwords.token`), matching the response for an invalid token. A suspended user's address is reported the same way.
- **Registration**: Registration reveals email existence via the database uniqueness constraint. This flow is strictly rate limited.
- **Availability checks**: `CheckEmailAvailabilityAction`, `CheckUsernameAvailabilityAction` and `CheckRoleSlugAvailabilityAction` tell whether an email address, a username or a role slug is taken, so that a form can say so as the user types. They answer with `Studeo\Identity\Support\Availability` (`available`, `unchanged`, `invalid_format`, `reserved`, `taken`, `cooldown`), judge by the same rules as the Actions that save, write nothing and dispatch no event, and take one attempt of the limiter `identity.limiters.availability` (the rate of `identity.rate_limits.availability`, keyed by the signed-in user or, for a guest, by the address of the request: a host behind a proxy configures its trusted proxies) before they answer; a check that exceeds the limit throws `Illuminate\Http\Exceptions\ThrottleRequestsException`, as the limiter of a route does. Only the email check may be called by a guest. They are never offered for sign-in, forgot password, reset password or the second factor.

### Throttling Invariant
- Every credential endpoint, sensitive operation, and administrative route is governed by an explicit named limiter. The full throttled surface comprises:
  - Credential endpoints: `POST /login` (`login.store`), `POST /register` (`register.store`), `POST /forgot-password` (`password.email`), `POST /reset-password` (`password.update`), `GET /email/verify/{id}/{hash}` (`verification.verify`), `POST /email/verification-notification` (`verification.send`), `POST /user/confirm-password` (`password.confirm.store`), `PUT /user/password` (`user-password.update`), `PUT /user/profile-information` (`user-profile-information.update`), `GET /api/identity/profile` (`identity.profile.show`), `PATCH /api/identity/profile` (`identity.profile.update`), `GET /api/identity/sessions` (`identity.sessions.index`), `GET /api/identity/passkeys` (`identity.passkeys.index`), `PUT /api/identity/username` (`identity.username.update`), `POST /two-factor-challenge` (`two-factor.login.store`), `POST /user/confirmed-two-factor-authentication` (`two-factor.confirm`), `GET /passkeys/login/options` (`passkey.login-options`), `POST /passkeys/login` (`passkey.login`), `GET /passkeys/confirm/options` (`passkey.confirm-options`), `POST /passkeys/confirm` (`passkey.confirm`), `GET /user/passkeys/options` (`passkey.registration-options`), `POST /user/passkeys` (`passkey.store`), `GET /identity/email-change/{change}/confirm` (`identity.email-change.confirm`), and `GET /identity/email-change/{change}/cancel` (`identity.email-change.cancel`).
  - Sensitive operations: `POST /user/two-factor-authentication` (`two-factor.enable`), `DELETE /user/two-factor-authentication` (`two-factor.disable`), `GET /user/two-factor-qr-code` (`two-factor.qr-code`), `GET /user/two-factor-secret-key` (`two-factor.secret-key`), `GET /user/two-factor-recovery-codes` (`two-factor.recovery-codes`), `POST /user/two-factor-recovery-codes` (`two-factor.regenerate-recovery-codes`), `DELETE /user/passkeys/{passkey}` (`passkey.destroy`), `POST /api/identity/sessions/logout-others` (`identity.sessions.destroy-others`), `DELETE /api/identity/account` (`identity.account.destroy`), and `DELETE /api/identity/email-change` (`identity.email-change.destroy`).
  - Administrative endpoints: `POST /api/identity/admin/users` (`identity.admin.users.store`), `POST /api/identity/admin/users/{user}/invitation` (`identity.admin.users.invitation.resend`), `POST /api/identity/owner/handover` (`identity.owner.handover`), `GET /api/identity/admin/roles` (`identity.admin.roles.index`), `GET /api/identity/admin/roles/{role}` (`identity.admin.roles.show`), `GET /api/identity/admin/abilities` (`identity.admin.abilities.index`), `POST /api/identity/admin/roles` (`identity.admin.roles.store`), `PATCH /api/identity/admin/roles/{role}` (`identity.admin.roles.update`), `DELETE /api/identity/admin/roles/{role}` (`identity.admin.roles.destroy`), `PUT /api/identity/admin/roles/{role}/abilities` (`identity.admin.roles.abilities.sync`), `PUT /api/identity/users/{user}/roles/{role}` (`identity.users.roles.assign`), `DELETE /api/identity/users/{user}/roles/{role}` (`identity.users.roles.revoke`), and `GET /api/identity/assignable-roles` (`identity.assignable-roles.index`).

- A frontend that runs an Action without passing the route of that action (a Livewire update request does not) takes an attempt from the named limiter of the route with `Studeo\Identity\Support\ActionLimit::consume(string $logicalName)`, where the logical name is the key of `identity.limiters` (for example `password_change`, `account_update`, `username_change`, `sensitive`, `two_factor`); the limiter keys the attempt by the signed-in user, or by the address of the request, as it does on the route, and a refused attempt throws the exception of a route limiter (HTTP 429 with `Retry-After`).

### Confirmation Invariant
- Where Identity exposes an HTTP route that changes credentials, roles, users or the account (including `DELETE /api/identity/account`, `DELETE /api/identity/email-change`, the administrative role write routes `POST /api/identity/admin/roles`, `PATCH /api/identity/admin/roles/{role}`, `DELETE /api/identity/admin/roles/{role}`, `PUT /api/identity/admin/roles/{role}/abilities`, and the role assignment write routes `PUT /api/identity/users/{user}/roles/{role}` and `DELETE /api/identity/users/{user}/roles/{role}`), it requires recent confirmation; the owner role is granted over HTTP only by the handover of the global administrator.

---

## 13. Separately Hosted Frontend Recipe

Separately hosted Single Page Applications (SPAs) communicate with Identity via cookie-based session authentication supported by Laravel Sanctum:

### Same Registrable Domain Limit
- The frontend SPA and backend API **must share the same registrable domain** (e.g. `app.example.com` and `api.example.com` sharing `.example.com`).
- Cross-site cookies across different registrable domains (e.g. `frontend.com` to `backend.com`) are blocked by modern browser privacy controls and are not supported. Cross-site architectures require API bearer tokens, which are out of scope for this release.

### Domain and Session Configuration
```php
// config/session.php
'domain' => '.example.com',
'same_site' => 'lax',
'secure' => true,
'http_only' => true,

// config/sanctum.php
'stateful' => [
    'app.example.com',
],
```

### CORS Configuration (`config/cors.php`)
```php
'paths' => [
    'sanctum/csrf-cookie',
    'login',
    'logout',
    'register',
    'forgot-password',
    'reset-password',
    'user/password',
    'user/profile-information',
    'user/confirmed-password-status',
    'user/confirm-password',
    'email/verification-notification',
    'email/verify/*',
    'two-factor-challenge',
    'user/two-factor-authentication',
    'user/confirmed-two-factor-authentication',
    'user/two-factor-qr-code',
    'user/two-factor-secret-key',
    'user/two-factor-recovery-codes',
    'passkeys/*',
    'user/passkeys',
    'user/passkeys/*',
    'identity/email-change/*',
    'api/identity/*',
],
'supports_credentials' => true,
'allowed_origins' => [
    'https://app.example.com',
],
'allowed_headers' => ['*'],
'allowed_methods' => ['*'],
```

### Component Responsibilities
- **What Sanctum Supplies**: `EnsureFrontendRequestsAreStateful` middleware (to enable cookie authentication on configured SPA domains) and `GET /sanctum/csrf-cookie` (to issue the `XSRF-TOKEN` cookie).
- **What Web Middleware Supplies**: Session management, cookie encryption, and CSRF token validation (`PreventRequestForgery`).
- **Identity Routes**: The endpoints under `/api/identity/*` are in the `api` group; they use the guard `web` unless the key `identity.api.guard` names another (`sanctum` for a host that added Sanctum for tokens), and they need a session for the password confirmation.
- **Which Requests Are Stateful**: The routes of Identity that answer JSON run in the `api` group, which starts no session: the host adds `EnsureFrontendRequestsAreStateful` to that group (`statefulApi()` in the bootstrap file does this), and the key `sanctum.stateful` decides which requests use the session. The routes of Fortify and Passkeys run in the `web` group and use the session of the request. A POST, PUT, PATCH or DELETE request from a frontend on another subdomain is refused with HTTP 419 unless it carries the `X-XSRF-TOKEN` header with the value of the `XSRF-TOKEN` cookie that `GET /sanctum/csrf-cookie` issued for the same session.

---

## 14. Dependencies

### Runtime Dependencies
- `php`: Supported PHP runtime.
- `illuminate/support`, `illuminate/database`, `illuminate/auth`, `illuminate/session`, `illuminate/validation`, `illuminate/routing`, `illuminate/events`, `illuminate/notifications`: Core Laravel components.
- `laravel/fortify`: Authentication controllers and pipelines.
- `laravel/passkeys`: WebAuthn ceremony handling and model support.
- `laravel/sanctum`: Required by host applications that serve a separately hosted frontend application using cookie-based authentication.
