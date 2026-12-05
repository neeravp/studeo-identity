# Design

Identity is deliberately strict. This document states the principles behind it and the reason for each one. The behaviour (routes, configuration keys, events, tables) is specified in [`SPEC.md`](SPEC.md); the public classes are in [`API.md`](API.md).

## What Identity is for

Identity gives a Laravel application the account side of a user: registration, sign-in, password recovery, two-factor codes, passkeys, email verification, roles, a small profile, the list of signed-in devices and deletion of the account. It is built on `laravel/fortify` and adds the pieces Fortify leaves to the application, with defaults chosen for an application that holds other people's accounts.

It is headless. It contains no view, component, page, stylesheet or script. Everything it does is reachable through routes that answer JSON (and a redirect for a browser form) and through Actions that other code can call. Separate frontend packages build the screens on top of that surface.

## Principles

### 1. Fortify does what Fortify does

Login throttling, password reset, email verification, password confirmation, authenticator codes, recovery codes and passkeys are Fortify's. Identity wires them, tightens them where its principles require it, and tests that wiring. It does not copy their logic.
*Why:* security code that is written twice is fixed once. Every line Identity does not own is a line that is maintained, reviewed and patched elsewhere.

### 2. Nothing cryptographic is written by hand

Hashing is the framework's hasher. Randomness comes from the framework's secure helpers. A password is compared by the user provider, never by Identity.
*Why:* hand-written comparison and hashing are where subtle holes live, and the framework already has reviewed versions.

### 3. The host keeps its user model

Identity does not ship, replace or subclass the application's `User` model or its migration. The model gains traits and interfaces. Identity's tables read the user model, its table and its key type from configuration; an integer, UUID or ULID key works and any other key type is refused with a named error.
*Why:* the user model is the application's most customised class. A package that owns it forces every host to fight it.

### 4. Headless, with a surface that frontends can rely on

The core has no user interface. The routes, the JSON shapes, the events, the configuration keys and the tables are a contract, and a frontend uses only that contract. A need that the contract lacks is a change to the core, made first.
*Why:* two frontends (and any single-page application hosted elsewhere) can only share a backend if the backend does not know about any of them. Both the HTTP layer and the Actions stay in the core, so a frontend may use whichever suits its stack.

### 5. Fail closed

A role is found by its slug and is never created implicitly. An unknown role, feature, option or configuration value is an exception, not a guess. A route whose Fortify feature is switched off does not exist. A limiter name that is missing is an error, not a route without a limit. The package refuses to boot in a configuration where its protections would silently not run.
*Why:* a security package that degrades quietly when it is misconfigured is worse than one that stops.

### 6. Roles never come from the person asking

Self-service input (registration, profile, account) never names a role. The Owner and the Global Admins define roles and map abilities to them (a Global Admin never a role of the tier `global_admin`), and a role named in the path of an administrative route is looked up in the database and refused if it is the owner role. The owner role is granted over HTTP only by the handover, which moves it from its one holder to another user in a single transaction.
*Why:* privilege escalation by request input is the most common authorisation failure. Making the paths to a role few, explicit and confirmed leaves little to audit.

### 7. One owner, and a hierarchy below

There is exactly one holder of the administrator role, the owner role, at any moment. The first is created by a console command or a seeder, never by a route, and the role changes hands only by the handover, which needs recent confirmation, a target with a verified email address, and notifies both people.
*Why:* a single named owner of the highest privilege is easy to reason about, and a handover that cannot leave the application with none or with two removes the recovery scenarios that an ordinary role change would need.
The step-by-step workflow, the checks in order and what the handover changes are in the section "The Administrator Handover" of `SPEC.md`.
Below the Owner a role has a tier: Global Admin (appointed and managed only by the Owner), Domain Admin (appointed by the Owner or a Global Admin, with a domain) or ordinary. One rule decides everything: an actor manages a user only when the target's highest tier is strictly below the actor's, so a peer is never managed. Domains come from the abilities (the first segment of `forum.channel.create` or `app.forum.export` is `forum`), so a Domain Admin passes every ability of its domain, also those that a host adds later, with no mapping.
The rule is written once (`RoleHierarchy`), which leaves no second place where a hierarchy can drift. A table that said which role may give which role was rejected: every change of the hierarchy would have had to be made in two places.

### 8. The administrator is not above the person's own account

The bypass of the authorisation Gate (the Owner and the Global Admins for every ability, a Domain Admin for the abilities of its domain) never opens an ability owned by Identity (names beginning with `identity.`). No administrator can set another user's name, password or credentials; the administrator can invite a user or send a reset link so that the person chooses their own password. The bypass allows and never denies, so a package's own policies still decide everything else.
*Why:* an account holder's credentials belong to the account holder. The powerful role is also the most valuable target; it should not be able to impersonate.

### 9. Authorisation and validation live in Actions

An Action authorises through the Gate and validates the business rules; the form request only checks the shape of the input. An Action that runs before anyone is signed in carries a `PublicAction` attribute with a stated reason and may be called only from the few places that the design names (Fortify adapters, the console command, the seeders, and a signed link where the signature is the proof).
*Why:* one rule set then serves a route, a Livewire component, an Inertia page, a command and the host's own code alike, and the exceptions to "authorise first" are visible in the source and checked by a test.

### 10. Every credential flow is throttled, and nothing reveals who exists

Login, registration, password reset, the two-factor code, recovery codes, passkeys and password confirmation each have a limiter named in the configuration. The defaults are strict and none is off by default. Login and password reset answer alike for a known and an unknown address, and an attempt for an unknown user spends the time of a real hash comparison.
*Why:* guessing and enumeration are the first things an attacker tries, and a limit that must be switched on is often never switched on.

### 11. Sensitive changes need recent confirmation

Every route that changes a credential, a role, a user or the account requires a recent confirmation of the password or a passkey, with a timeout from configuration.
*Why:* a stolen session or an unattended browser should not be enough to take over an account.

### 12. Changing how you sign in is never silent

Adding or removing a passkey, enabling or disabling a second factor, regenerating recovery codes, and changing or resetting the password each send a notice to the account's address. A change of email address is not applied at once: it waits for confirmation from the new address and for a cooling-off period, and the old address receives a link that cancels it and ends every session. A password reset or change also discards an open email change. A reset can, on request, remove the account's passkeys.
*Why:* an attacker who holds a session or a mailbox for a short time must not be able to turn that into a permanent change that the owner finds out about too late.

### 13. A suspended account is blocked everywhere

A suspended user cannot sign in, cannot finish a pending two-factor sign-in, cannot reset a password, loses sessions, remember-me token, reset tokens and any open email change, and is refused on every request of an existing session, on every session driver.
*Why:* a suspension that leaves one door open is not a suspension.

### 14. Secrets are never at rest in plain text

Two-factor secrets and recovery codes are encrypted; passwords are hashed. A stored value that must be shown again (recovery codes) is encrypted and not hashed, and a test proves it is not plain text.
*Why:* a leaked database should not hand over the second factor.

### 15. Restricted accounts are answered, not guessed at

When an account must act before it can continue (change a breached password, set up a second factor, verify the email address), every route except a short list for that reason answers with a distinct status and a machine-readable code. A route that is on no list is restricted.
*Why:* a frontend needs to know why a request was refused to send the person to the right screen, and a list that must name every restricted route would fail open.

### 16. Names, tables and keys are the application's to choose

Tables are prefixed and their names configurable; migrations are idempotent, use string columns for enums, and keep every index and foreign key name within the limit of the supported databases. Email addresses are stored trimmed and in lower case; usernames are lower case and unique on the stored value; role slugs are normalised before they are compared.
*Why:* a package shares a database with an application it has never seen, and two spellings of one identifier become two accounts.

### 17. Other packages see authors, not users

Applications and sibling packages reach Identity through its contracts and data objects only, never through its models. The contract that other packages use returns an author with a public username and no email address.
*Why:* a forum or a blog needs a byline; handing it the user model would hand it everything else.

### 18. Dependencies point one way

The frontends and the packages of the applications (a forum, a blog, the modules) depend on Identity, never the other way. Identity may use a package that sits below it and does not require it, as it uses `studeo/images` for the avatar; it never imports a frontend or any package that requires Identity, and a test reads the declared packages to say so.
*Why:* a cycle between Identity and the code that builds on it would make neither usable alone, while a shared lower package keeps one image encoder for every module.

### 19. The package follows its own rules

The architecture is enforced by tests and by `studeo/check` over the package's own source with an empty baseline: layers that may import only the layers named for them, final classes, Actions with one public method, no static input or output, no view or frontend file in the core. Every documented behaviour has a test, and each test is proved by a deliberate break.
*Why:* a rule that nothing checks is a wish, and a security package whose structure drifts stops being reviewable.

## Choices and the reasons

### Identity registers its own routes

Fortify's routes use one global confirmation timeout. Identity needs the timeout from its own configuration on every protected route, so it disables Fortify's route registration and registers its own with the same methods, paths and names; a test compares them with Fortify's route file. A configuration switch turns off whole groups of routes (credentials, account, administration) for a frontend that calls the Actions directly.
*Rejected:* keeping Fortify's routes and adding middleware around them, which cannot change the timeout of a route that Fortify registered; and splitting the HTTP layer into a package of its own, which adds a package to release in step for a gain the switch already gives.

### Roles are slugs in the database; abilities belong to the application

Packages and application modules publish abilities and own no roles. The application defines roles and maps abilities to them, with an ability catalogue that the application registers. Identity registers one `Gate::before` that allows an ability mapped to one of the user's roles, allows every non-Identity ability to the Owner and the Global Admins and every ability of its domain to a Domain Admin, and never denies.
*Rejected:* a permissions package (a large dependency and a second source of truth); hard-coded roles in each package (every package would depend on every other); and a bypass that denies (it would override the policies of packages it cannot see).

### An email change is a row, not an overwrite

A requested change is a record with its own confirmation, cooling-off time and history, not a new value written over the old one. The old address stays the account and recovery address until the change applies.
*Rejected:* writing the new address at once and mailing the old one, which gives an attacker with a live session a way to take the mailbox that recovers the account.

### Passkeys are removed at a reset, the second factor is not

A reset may remove the account's passkeys when the user asks. It does not remove or replace the authenticator secret.
*Why:* a passkey is not a step of the password sign-in, so removing it costs a mailbox-only attacker nothing and removes a planted one. Removing a secret that is not yet confirmed would let that same attacker strip the owner's second factor and sign in with the new password.

### The breached-password check can fail, and then it is repeated

The check against known breaches fails open when the service cannot be reached, so that registration does not stop with it. The account is flagged, the password is checked again at the next sign-in, and a breached one restricts the account until it is changed.
*Rejected:* failing closed (an outage of a third party would stop every registration and password change), and never repeating the check (the weak password would stay forever).

### Sessions need the database driver

The list of signed-in devices and "log out other devices" read the sessions table, so they work only with the `database` session driver, and answer with a not-implemented status and a named message under any other. Ending other sessions after a password change works on every driver.
*Rejected:* emulating a session list on other drivers, which would be a second, less accurate implementation of something the driver does not record.

### The avatar is one column and a store behind a contract

The profile keeps one string for the avatar: the string that the store returned for an uploaded picture. The profile update does not take an avatar, so the picture has one way in and one way out (the two Actions of the avatar), and the column never holds an address that a user typed. The data objects call the address to show `avatar`, like the column. The store re-encodes every picture to WebP in the sizes of a preset, so the browser's crop is never trusted, and the files of a replaced, removed or deleted avatar are removed by a queued job after the change has committed, so a failed change loses nothing and a slow disk does not slow a request. A host that keeps pictures elsewhere rebinds the contract.
*Rejected:* a second column for the address (two columns that must never both be set), the removal inside the request (a remote disk can be slow or fail), and keeping the uncropped original (it carries the place where a photo was taken).

### Deletion is immediate

Deleting an account removes it at once, in one transaction, after a cancelable event that the host can veto. The username is reserved for a time. The last holder of the owner role cannot delete themselves.
*Rejected:* a grace period, because Identity does not know what the application owes a deleted user; soft deletion belongs to the host's model and is refused.

### The core supports two databases

The package is tested on PostgreSQL and MySQL. SQLite is not promised, because some behaviour (row locks, a second connection) is exactly what the tests need.

### Single-page applications use the session cookie

A separately hosted frontend signs in through the cookie-based flow of `laravel/sanctum`, which Fortify's JSON routes support. The package documents and tests that recipe, with Sanctum only as a development dependency.
*Rejected:* issuing API tokens in the first release; tokens are a different feature with their own lifecycle.

## Non-goals

- A user interface of any kind.
- API tokens and OAuth.
- Listing or searching users, or editing another user's profile; an administrator acts on a user by key, and the application's own administration screen supplies it.
- A permissions engine: Identity maps the application's abilities to the application's roles and holds none of its own domain permissions.
- Social login and single sign-on.
- Re-implementing Fortify, or rewriting its internals.
- Soft deletion of users, and a grace period for deleting an account.
- Support for a user model whose key is neither an integer, a UUID nor a ULID.
