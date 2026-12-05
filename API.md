# Identity API

What a caller of `studeo/identity` can use or extend: the classes, with the call of each Action, the properties of each data class and the contract for other packages. Behaviour, routes, configuration keys, events and the database schema are specified in [SPEC.md](SPEC.md); the reasons are in [DESIGN.md](DESIGN.md). Every class is in the namespace `Studeo\Identity`.

## Table of Contents

<!-- generated:contents -->
- [1. Conventions](#1-conventions)
- [2. Actions](#2-actions)
- [3. Data classes](#3-data-classes)
- [4. Events](#4-events)
- [5. Exceptions](#5-exceptions)
- [6. Models and the host user model](#6-models-and-the-host-user-model)
- [7. Authorisation](#7-authorisation)
- [8. Console commands and seeders](#8-console-commands-and-seeders)
- [9. The contract for other packages](#9-the-contract-for-other-packages)
- [10. Extension points](#10-extension-points)
- [11. Rules](#11-rules)
<!-- /generated:contents -->

## 1. Conventions

- The classes named in this document are the public surface. Everything else (the listeners, the notifications, the HTTP controllers, the adapters for Fortify and the remaining classes of `Support`) is internal and may change in any release.
- Classes are `final`, except the abstract seeder named in section 8. Extend Identity through the points in section 10, not by subclassing.
- An Action is a class with one public method, `__invoke`. The first parameter is the actor, the authenticated user who performs the action, and the Action authorises it through a Gate ability named in SPEC. The last column of the Action table lists the Actions that may be called without an actor and the reason each gives.
- An Action that fails throws one of the exceptions of section 5, Laravel's `AuthorizationException` or its `ValidationException`. An Action that changes state dispatches its events after the commit; the events are in SPEC.
- An input data class is a readonly class built with its static method `fromValidated`, which takes the validated payload. An output data class is a readonly class with `toArray()` and `jsonSerialize()`; its keys are the property names in snake case.

## 2. Actions

All Actions live in `Studeo\Identity\Actions`.

<!-- generated:actions -->
| Action | Call | Callable without an actor |
| --- | --- | --- |
| `AdministratorExistsAction` | `__invoke(): bool` | Tells whether the first administrator exists before anyone is signed in. |
| `ApplyEmailChangeAction` | `__invoke(string\|int $changeId): bool` | Applies a confirmed email change whose time has come, from the confirm Action, the sign-in and the console command, where nobody acts. |
| `AssignRoleAction` | `__invoke(Authenticatable $actor, Model $user, string $slug): void` | - |
| `AuthenticateUserAction` | `__invoke(string $login, string $password): ?Model` | Authenticates a user by email or username mitigating timing attacks. |
| `CancelEmailChangeAction` | `__invoke(string\|int $changeId): void` | Cancels a pending email change from the signed link mailed to the old address, where nobody is signed in. |
| `ChangePasswordAction` | `__invoke(Authenticatable $actor, Model $user, ChangePasswordInput $input): void` | - |
| `ChangeUserEmailAction` | `__invoke(Authenticatable $actor, Model $target, string $email): void` | - |
| `CheckEmailAvailabilityAction` | `__invoke(string $email, ?Model $user = null): Availability` | Tells a guest at registration, or a signed-in user in a form, whether an email address is taken, for live feedback; it is limited and writes nothing. |
| `CheckRoleSlugAvailabilityAction` | `__invoke(Authenticatable $actor, string $slug): Availability` | - |
| `CheckUsernameAvailabilityAction` | `__invoke(Authenticatable $actor, Model $user, string $username): Availability` | - |
| `ConfirmEmailChangeAction` | `__invoke(Authenticatable $actor, Model $user, string\|int $changeId): void` | - |
| `ConfirmTwoFactorAction` | `__invoke(Authenticatable $actor, Model $user, string $code): void` | - |
| `CreateAdminAction` | `__invoke(CreateAdminInput $input): Model` | Creates the first administrator from the console command or the seeder, where nobody is signed in. |
| `CreateRoleAction` | `__invoke(Authenticatable $actor, CreateRoleInput $input): Role` | - |
| `CreateUserAction` | `__invoke(Authenticatable $actor, CreateUserInput $input): Model` | - |
| `DefineRolesAction` | `__invoke(array $definitions): void` | Defines the initial roles and their abilities from a seeder, where nobody is signed in. |
| `DeleteAccountAction` | `__invoke(Authenticatable $actor, Model $user): void` | - |
| `DeletePasskeyAction` | `__invoke(Authenticatable $actor, Model $user, string $passkeyId): void` | - |
| `DeleteRoleAction` | `__invoke(Authenticatable $actor, Role $role): void` | - |
| `DeleteUserAction` | `__invoke(Authenticatable $actor, Model $target, ?string $reason = null): void` | - |
| `DescribeUserAction` | `__invoke(Authenticatable $actor, Model $user, ?UserProfile $profile, array $roles): AdminUserListItemData` | - |
| `DisableTwoFactorAction` | `__invoke(Authenticatable $actor, Model $user): void` | - |
| `DiscardEmailChangeAction` | `__invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): void` | - |
| `EnableTwoFactorAction` | `__invoke(Authenticatable $actor, Model $user, bool $force = false): void` | - |
| `HandOverAdministratorAction` | `__invoke(Authenticatable $actor, Model $target): void` | - |
| `ListAbilitiesAction` | `__invoke(Authenticatable $actor): array` | - |
| `ListAssignableRolesAction` | `__invoke(Authenticatable $actor): array` | - |
| `ListEmailChangesAction` | `__invoke(Authenticatable $actor, Model $user): array` | - |
| `ListPasskeysAction` | `__invoke(Authenticatable $actor, Model $user): array` | - |
| `ListRolesAction` | `__invoke(Authenticatable $actor): array` | - |
| `ListUserSessionsAction` | `__invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): array` | - |
| `ListUsersAction` | `__invoke(Authenticatable $actor, UserListInput $input): LengthAwarePaginator` | - |
| `LogoutOtherSessionsAction` | `__invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): void` | - |
| `MapRoleAbilityAction` | `__invoke(Authenticatable $actor, Role $role, string $ability): void` | - |
| `RegenerateRecoveryCodesAction` | `__invoke(Authenticatable $actor, Model $user): void` | - |
| `RegisterUserAction` | `__invoke(RegisterUserInput $input): Model` | Registers a new user account and creates their profile before authentication. |
| `ReinstateUserAction` | `__invoke(Authenticatable $actor, Model $target, ?string $reason = null): void` | - |
| `RemoveAvatarAction` | `__invoke(Authenticatable&Model $actor, Authenticatable&Model $user): void` | - |
| `ResendInvitationAction` | `__invoke(Authenticatable $actor, Model $user): void` | - |
| `ResetPasswordAction` | `__invoke(Model $user, ResetPasswordInput $input): void` | Resets user password following token verification before authentication. |
| `RevokeRoleAction` | `__invoke(Authenticatable $actor, Model $user, string $slug): void` | - |
| `ShowAssignmentTargetAction` | `__invoke(Authenticatable $actor, Model $user): AssignmentTargetData` | - |
| `ShowProfileAction` | `__invoke(Authenticatable $actor, Model $user): UserData` | - |
| `ShowRoleAction` | `__invoke(Authenticatable $actor, Role $role): RoleData` | - |
| `ShowTwoFactorAction` | `__invoke(Authenticatable $actor, Model $user): TwoFactorData` | - |
| `ShowUserAction` | `__invoke(Authenticatable $actor, Model $user): AdminUserListItemData` | - |
| `SuspendUserAction` | `__invoke(Authenticatable $actor, Model $target, ?string $reason = null): void` | - |
| `SyncRoleAbilitiesAction` | `__invoke(Authenticatable $actor, Role $role, array $abilities): void` | - |
| `SyncRolesAction` | `__invoke(Authenticatable $actor, Model $user, array $slugs): void` | - |
| `UnmapRoleAbilityAction` | `__invoke(Authenticatable $actor, Role $role, string $ability): void` | - |
| `UpdateAccountDetailsAction` | `__invoke(Authenticatable $actor, Model $user, UpdateAccountDetailsInput $input): void` | - |
| `UpdateAvatarAction` | `__invoke(Authenticatable&Model $actor, Authenticatable&Model $user, SplFileInfo $file): void` | - |
| `UpdateProfileAction` | `__invoke(Authenticatable&Model $actor, Authenticatable&Model $user, UpdateProfileInput $input): void` | - |
| `UpdateRoleAction` | `__invoke(Authenticatable $actor, Role $role, UpdateRoleInput $input): Role` | - |
| `UpdateUsernameAction` | `__invoke(Authenticatable $actor, Model $user, string $username): void` | - |
<!-- /generated:actions -->

Sign-in, registration and passwords:
- `RegisterUserAction` registers an account, with its profile and the default role.
- `AuthenticateUserAction` authenticates a user by email address or username.
- `ChangePasswordAction` changes the password of the signed-in user after checking the current one.
- `ResetPasswordAction` sets a new password after a reset link, and removes the passkeys of the user when asked.

Roles and abilities:
- `AdministratorExistsAction` tells whether the first administrator exists.
- `CreateAdminAction` creates the first administrator.
- `HandOverAdministratorAction` hands the administrator role over to another user: the only way over HTTP to move that role (the whole workflow is in section 4.11 of `SPEC.md`).
- `DefineRolesAction` defines the initial roles and their abilities from a seeder.
- `CreateRoleAction`, `UpdateRoleAction` and `DeleteRoleAction` create, change and delete a role.
- `ListRolesAction` and `ShowRoleAction` read roles with their abilities and the number of users who hold each.
- `ListAbilitiesAction` lists every registered ability.
- `MapRoleAbilityAction`, `UnmapRoleAbilityAction` and `SyncRoleAbilitiesAction` map an ability to a role, unmap it, or replace the whole set.
- `ListAssignableRolesAction` lists the roles that the actor may assign: every role but the owner role for the holder of the owner role, none for anyone else.
- `ShowAssignmentTargetAction` describes the user whose roles the actor may change: the name, the roles that apply and the roles held. It is open to the holder of the owner role.
- `AssignRoleAction`, `RevokeRoleAction` and `SyncRolesAction` give a user a role, take it away, or replace the whole set.

Availability, for live feedback in a form (each answers with `Studeo\Identity\Support\Availability`, is limited by `identity.limiters.availability` and writes nothing):
- `CheckEmailAvailabilityAction` tells whether an email address is taken; a guest may call it, and a signed-in user passes themself to have their own address answered `unchanged`.
- `CheckUsernameAvailabilityAction` tells a signed-in user whether a username is free for them: reserved, not valid, their own, in the cooldown, taken or available.
- `CheckRoleSlugAvailabilityAction` tells an administrator whether the slug of a role is free.

Users, by an administrator:
- `CreateUserAction` creates an account and invites its owner by email, and `ResendInvitationAction` sends the invitation again.
- `SuspendUserAction`, `ReinstateUserAction` and `DeleteUserAction` suspend, reinstate and delete an account.
- `ChangeUserEmailAction` changes the address of another user, and `ListEmailChangesAction` lists the applied changes of a user.
- `ListUsersAction` lists the users for the global administrator, one page at a time, in an order the list offers, with filters by status, invitation and role and a search text, and says for each user which of the administrator's actions are open.
- `ShowUserAction` describes one user in the same way for the administrator, so that a screen for one user needs no search of the list; `DescribeUserAction` makes that description for both and takes the profile and the roles of the user from its caller (the list loads them for a whole page at once).

Email change by the user:
- `UpdateAccountDetailsAction` changes the name and requests a new address.
- `ConfirmEmailChangeAction` confirms the request from the link mailed to the new address, and `ApplyEmailChangeAction` applies a confirmed change when its time has come.
- `CancelEmailChangeAction` cancels the request from the link mailed to the old address, and `DiscardEmailChangeAction` discards it for the signed-in user.

Profile, username, sessions and the account:
- `ShowProfileAction` reads the account state of the signed-in user, and `UpdateProfileAction` changes the profile fields.
- `UpdateAvatarAction` sets the avatar of a user to an uploaded picture, which `AvatarStorage` re-encodes, and `RemoveAvatarAction` removes it; the files of a replaced or removed picture are removed by a queued job after the change has committed. The picture changes only through these two Actions: the profile update takes no avatar.
- `UpdateUsernameAction` changes the username.
- `ListUserSessionsAction` lists the active sessions and `LogoutOtherSessionsAction` ends all but the current one; both need the `database` session driver.
- `DeleteAccountAction` deletes the account of the signed-in user.

Two-factor authentication of the signed-in user (the routes of Fortify call these Actions; they ask for no password confirmation and take no attempt from a limiter, see the last section of this part):
- `ShowTwoFactorAction` reads what the user may see: whether it is on and confirmed, the QR code and the secret key while the secret is not confirmed, and the recovery codes.
- `EnableTwoFactorAction` makes a secret and recovery codes that are not confirmed, and `ConfirmTwoFactorAction` confirms the secret with a code from the authenticator application.
- `DisableTwoFactorAction` turns it off, and `RegenerateRecoveryCodesAction` replaces the recovery codes.

The passkeys of the signed-in user (the route of the list and the route that deletes call these Actions; like the Actions above they ask for no password confirmation and take no attempt from a limiter):
- `ListPasskeysAction` lists them, oldest first, as `PasskeyData`.
- `DeletePasskeyAction` removes one by its id; a passkey that does not exist, or that is someone else's, is a not-found error of Eloquent.

Throttling for a frontend that does not pass the routes (a Livewire update request does not): `Studeo\Identity\Support\ActionLimit::consume(string $logicalName)` takes one attempt from the named limiter of `identity.limiters.<logicalName>` (for example `password_change`, `account_update`, `username_change`, `sensitive` or `two_factor`), keyed by the signed-in user, and throws the exception of a route limiter (HTTP 429 with `Retry-After`) when the attempts are used up.

Device names for a frontend that shows its own list of devices or sessions: `Studeo\Identity\Support\UserAgentLabel::of(?string $userAgent)` returns the readable name of a device from a user agent string ("Chrome on macOS"; a user agent that is not recognised, or `null`, gives "Unknown device"). The names of browsers and systems stay as they are; the words around them and the text for an unknown device go through the translator, so a host translates them in its own language file. The list of sessions uses it for the label of each session, so a frontend that names a new passkey after the device can use the same words.

## 3. Data classes

All data classes live in `Studeo\Identity\Data`. An input class carries what an Action needs; an output class is what an Action returns and what the routes answer.

<!-- generated:data -->
| Data class | Kind | Properties |
| --- | --- | --- |
| `AdminUserAbilitiesData` | output | `bool $suspend, bool $reinstate, bool $delete, bool $changeEmail` |
| `AdminUserData` | output | `string $id, string $name, string $username, string $email, array $roles, string $invitationStatus` |
| `AdminUserListItemData` | output | `string $id, string $name, ?string $username, string $email, bool $emailVerified, array $roles, string $status, string $invitationStatus, ?string $createdAt, AdminUserAbilitiesData $can` |
| `AssignableRoleData` | output | `string $slug, string $name, ?string $description` |
| `AssignmentTargetData` | output | `string $id, string $name, array $held, array $assignable` |
| `AuthorData` | output | `string $id, string $name, string $username, ?string $avatar, ?string $avatarSrcset` |
| `AvatarImageData` | output | `?string $url, ?string $srcset` |
| `AvatarRequirementsData` | output | `int $width, int $height, int $maxBytes` |
| `ChangePasswordInput` | input | `string $currentPassword, string $password, string $passwordConfirmation` |
| `CreateAdminInput` | input | `string $name, string $email, string $password, string $passwordConfirmation` |
| `CreateRoleInput` | input | `string $name, string $slug, ?string $description, ?string $tier, ?string $domain` |
| `CreateUserInput` | input | `string $name, string $email, array $roles` |
| `EmailChangeData` | output | `string $oldEmail, string $newEmail, string $changedAt` |
| `PasskeyData` | output | `string $id, string $name, ?string $createdAt, ?string $lastUsedAt` |
| `PendingEmailData` | output | `string $address, bool $confirmed, ?string $appliesAt` |
| `RegisterUserInput` | input | `string $name, string $email, string $password, string $passwordConfirmation` |
| `ResetPasswordInput` | input | `string $password, string $passwordConfirmation, mixed $removePasskeys` |
| `RoleData` | output | `string $slug, string $name, ?string $description, bool $owner, string $tier, ?string $domain, array $abilities, int $holders` |
| `RoleDefinitionInput` | input | `mixed $slug, mixed $name, mixed $description, array $abilities, mixed $tier, mixed $domain` |
| `SessionData` | output | `string $id, ?string $ipAddress, ?string $userAgent, string $label, int $lastActivity, bool $isCurrentDevice` |
| `TwoFactorData` | output | `bool $enabled, bool $confirmed, ?string $qrCodeSvg, ?string $qrCodeUrl, ?string $secretKey, array $recoveryCodes` |
| `UpdateAccountDetailsInput` | input | `?string $name, ?string $email` |
| `UpdateProfileInput` | input | `?string $bio, ?string $phone, ?string $timezone, array $provided` |
| `UpdateRoleInput` | input | `string $name, ?string $description, ?string $tier, ?string $domain, bool $domainGiven` |
| `UserData` | output | `string $id, string $name, string $username, string $email, bool $emailVerified, bool $twoFactorEnabled, bool $hasPasskeys, array $roles, ?string $bio, ?string $phone, ?string $avatar, ?string $avatarSrcset, ?string $timezone, ?PendingEmailData $pendingEmail` |
| `UserListInput` | input | `int $page, int $perPage, string $sort, ?string $status, ?string $invitation, ?string $role, ?string $search` |
<!-- /generated:data -->

## 4. Events

The events are listed with the parameters of their constructors in section 5 of [SPEC.md](SPEC.md). They live in `Studeo\Identity\Events` and are dispatched after the commit that caused them.

## 5. Exceptions

All exceptions live in `Studeo\Identity\Exceptions`.

<!-- generated:exceptions -->
| Exception | Extends |
| --- | --- |
| `AbilityNotMappableException` | `RuntimeException` |
| `AccountDeletionVetoedException` | `RuntimeException` |
| `AccountSuspendedException` | `ValidationException` |
| `AdministratorExistsException` | `RuntimeException` |
| `AvatarRejectedException` | `RuntimeException` |
| `EmailChangeNotPendingException` | `RuntimeException` |
| `FortifyGuardMismatchException` | `RuntimeException` |
| `FortifyMiddlewareGroupMissingException` | `RuntimeException` |
| `InvitationNotPendingException` | `RuntimeException` |
| `InvitationsUnavailableException` | `RuntimeException` |
| `LastOwnerException` | `RuntimeException` |
| `OwnerDefaultRoleException` | `RuntimeException` |
| `OwnerRoleDefinitionException` | `RuntimeException` |
| `OwnerRoleException` | `RuntimeException` |
| `RoleInUseException` | `RuntimeException` |
| `RoleNotFoundException` | `RuntimeException` |
| `TwoFactorConfirmationRequiredException` | `RuntimeException` |
| `UnknownRoleDomainException` | `RuntimeException` |
| `UnsupportedSessionDriverException` | `RuntimeException` |
<!-- /generated:exceptions -->

## 6. Models and the host user model

The host application keeps its own user model and adds the traits named in SPEC section 2. `HasRoles` gives `roles()` and `hasRole(string $slug)`; `HasProfile` gives `profile()`; `ResolvesLoginIdentifier` gives the `login_identifier` accessor that Fortify reads.

Identity's own models live in `Studeo\Identity\Models`:
- `Role` has its users, its abilities and the scopes `assignableBy`, `forSlug` and `heldBy`.
- `UserProfile` holds the username, the profile fields, the suspension and the password flags, with scopes and helpers such as `isSuspended`.
- `PendingEmailChange` holds a requested address change, with scopes for the open, due and applied rows.
- `RoleAbility` maps one ability to one role.
- `UsernameReservation` holds a username that nobody else may take for a while.

The names of the tables come from `Tables::name`, which reads the configuration, and `Tables::indexName` gives the name of an index or a foreign key that fits the limit of the database. `UserKey` reads the type of the key of the host user model (integer, UUID or ULID) and builds the foreign key columns of Identity's tables to match it; a migration of the host that refers to the user table can use it too.

## 7. Authorisation

The Gate abilities are named in SPEC section 9. The policy classes that answer them live in `Studeo\Identity\Policies`:
- `UserAccountPolicy` answers who may change account details, password and profile.
- `RoleManagementPolicy` answers who may manage roles (the Owner and the Global Admins) and who holds a role.
- `RoleAssignmentPolicy` answers who may assign which role to which user.
- `UserManagementPolicy` answers who may suspend and delete users and change their email addresses (the Owner and the Global Admins, over a user strictly below).
- The rule that ranks users and decides who may manage whom is `RoleHierarchy` (`Studeo\Identity\Models\RoleHierarchy`, in the Models folder because it reads `Role` and every layer that needs it may import Models; `RoleDomains` there holds the checks on the domain of a role); the policies, the Actions and the second-factor check all ask it, so that it exists once. `Role::assignableBy` is the one place of the table of who may give which role.
- `AbilityBypass` is the `Gate::before` callback that Identity registers; SPEC section 9 says what it opens and what it never opens.

Abilities of the host application are added with `AbilityRegistry::register`, which takes an array of names or a closure that returns one; `AbilityCatalogue` is the sorted list of all of them. Names that begin with `identity.` are reserved.

## 8. Console commands and seeders

<!-- generated:commands -->
| Command | Description |
| --- | --- |
| `identity:apply-email-changes` | Apply the confirmed email changes whose time has come and remove old pending and applied rows. |
| `identity:admin` | Create the initial administrator account. |
| `identity:install {--force : Go on although other sign-in code was found} {--frontend= : The frontend to require: none, livewire or inertia}` | Set the application up for Identity. |
<!-- /generated:commands -->

The seeders live in `Studeo\Identity\Database\Seeders`:
- `IdentityAdminSeeder` creates the first administrator from `identity.initial_admin`, for an unattended environment.
- `IdentityRolesSeeder` creates the administrator role and the default role (`identity-user` with the configuration that Identity ships).
- `RoleDefinitionsSeeder` is abstract: extend it and return the role definitions from `roles()`; it hands them to `DefineRolesAction`.

## 9. The contract for other packages

`UserLookupContract` is the only contract of Identity. Identity binds it to a read-only service. Another package depends on the contract and on `AuthorData`, never on Identity's models.

<!-- generated:contract -->
| Method | Meaning |
| --- | --- |
| `findAuthor(string\|int $id): ?AuthorData` | Find author metadata by user identifier for byline presentation. |
| `findAuthorByUsername(string $username): ?AuthorData` | Find author metadata by username for public profile routing. |
| `hasRole(string\|int $id, string $roleSlug): bool` | Determine if the user holds the given role slug. |
<!-- /generated:contract -->

## 10. Extension points

- Register the abilities of the application in a service provider with `AbilityRegistry::register`, then map them to roles with the Actions of section 2 or with a role seeder.
- Listen to the events of SPEC section 5 to send your own mail, write an audit log or start work after a change.
- Extend `RoleDefinitionsSeeder` to define the roles of the application.
- A frontend package that calls the Actions itself switches route groups off with `Identity::ignoreRoutes('credentials', 'account', 'api.account', 'api.admin')` (any of the four) in the `register` method of its provider; SPEC section 3 (the `routes` keys) says what stays in place.
- A frontend whose update requests do not name their page (a Livewire update goes to one route, whatever the page) registers `Identity::resolveRestrictedRouteUsing(fn (Request $request): ?string => ...)` in the `register` or `boot` method of its provider. The restriction of an account (SPEC section 4: a password that must change, a second factor or a verified address that is required) then judges the request by the route name that the resolver gives, so that the screen that a restricted account is sent to can work; null leaves the route of the request to count. Identity trusts the answer: name only a route that the request provably belongs to.
- A frontend package builds its `web` routes for the screens from `Studeo\Identity\Screens` (data only: the route name, the path, the middleware and the screen that follows an action); SPEC section 4.10 lists them. Identity registers none of them; a frontend registers the route of a screen only when `Screens::available($key)` is true, that is, when the route group and the Fortify feature that the screen needs are on.
- Mark an Action of your own that must run before anyone is signed in with `#[PublicAction('the reason')]`; the attribute refuses an empty reason.
- Replace nothing else: the routes, the Actions and the models are not meant to be swapped for other classes.

## 11. Rules

A frontend that checks a field as the user types uses these rule sets and never the rules of the Actions that save: the Actions are the authority and check everything again when they save. The rules here are the FORMAT of a value and read the configuration of the package; none of them asks the database or an external service. Whether an address, a username or a role slug is taken is a question for the availability Actions, which are limited. A static method is called on the class, the others on the object that the container gives (`app(PasswordRules::class)`). A frontend that lists the requirements of a password shows `PasswordRules::requirements()` and ticks the ones that `PasswordRules::evaluate()` says a typed password meets; it holds no rule of its own.

<!-- generated:rules -->
| Call | Meaning |
| --- | --- |
| `EmailRules::normalize(string $email): string` | The address as Identity stores it: trimmed and in lower case. |
| `EmailRules::format(): array` | The format of an address, without the question whether it is taken: for a field that is checked as the user types. |
| `EmailRules::forNewUser(): array` | The format of an address and the rule that no user has it: for the Action that saves a new user. |
| `EmailRules::forUser(Model $user): array` | The format of an address and the rule that no other user has it: for the Action that changes the address of a user. |
| `PasswordRules::make(): Password` | The rule that saves a password: the local rules and, when the configuration asks for it, the check against known breaches. |
| `PasswordRules::local(): Password` | The local rules of a password (length and characters of the configuration), without any call to a service: for a field that is checked as the user types. |
| `PasswordRules::requirements(): array` | The requirements that the configuration puts on a password, in the order to show them: the length, then each kind of character that it asks for; the check against known breaches is not one of them. |
| `PasswordRules::evaluate(string $password): array` | Which of the requirements a password meets, by rule: each is judged by the framework's own rule built from the same configuration, so a password meets all of them exactly when `local()` accepts it. |
| `PasswordRules::requiresUncompromised(): bool` | Whether the rule that saves a password checks it against known breaches. |
| `PasswordRules::uncompromisedThreshold(): int` | How many times a password may appear in the known breaches before it is refused. |
| `PasswordRules::uncompromisedTimeout(): int` | How many seconds the check against known breaches may take. |
| `ProfileRules::bio(): array` | The rules of the biography. |
| `ProfileRules::phone(): array` | The rules of the phone number. |
| `ProfileRules::timezone(): array` | The rules of the time zone. |
| `RoleRules::name(): array` | The rules of the name of a role. |
| `RoleRules::slug(): array` | The rules of the slug of a role: the format only, not the question whether it is taken. |
| `RoleRules::tier(): array` | The rules of the tier of a role. |
| `RoleRules::domain(): array` | The rules of the domain of a role: the format only, not the question whether the catalogue has it. |
| `RoleRules::description(): array` | The rules of the description of a role. |
| `UsernameRules::format(): array` | The format of a username as the Action that changes it decides it, without the question whether it is taken: for a field that is checked as the user types. |
<!-- /generated:rules -->
