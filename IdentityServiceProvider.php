<?php

declare(strict_types=1);

namespace Studeo\Identity;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Laravel\Fortify\Actions\ConfirmPassword;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkeys;
use Studeo\Identity\Actions\AuthenticateUserAction;
use Studeo\Identity\Console\ApplyEmailChangesCommand;
use Studeo\Identity\Console\CreateAdminCommand;
use Studeo\Identity\Console\InstallCommand;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Contracts\UserLookupContract;
use Studeo\Identity\Events\AdministratorHandedOver;
use Studeo\Identity\Events\RoleAbilitiesMapped;
use Studeo\Identity\Events\RoleDeleted;
use Studeo\Identity\Events\RoleUpdated;
use Studeo\Identity\Events\UsernameChanged;
use Studeo\Identity\Events\UserRoleAssigned;
use Studeo\Identity\Events\UserRoleRevoked;
use Studeo\Identity\Exceptions\FortifyGuardMismatchException;
use Studeo\Identity\Exceptions\FortifyMiddlewareGroupMissingException;
use Studeo\Identity\Exceptions\TwoFactorConfirmationRequiredException;
use Studeo\Identity\Fortify\AuthenticateUsingAdapter;
use Studeo\Identity\Fortify\ChangePasswordAdapter;
use Studeo\Identity\Fortify\ConfirmPasswordByUserKey;
use Studeo\Identity\Fortify\CreateNewUserAdapter;
use Studeo\Identity\Fortify\EnableTwoFactorKeepingConfirmedSecret;
use Studeo\Identity\Fortify\InvalidTokenPasswordResetFailureResponse;
use Studeo\Identity\Fortify\RefuseSuspendedPasskeyLogin;
use Studeo\Identity\Fortify\ResetPasswordAdapter;
use Studeo\Identity\Fortify\StorePasskeyWithUniformFailure;
use Studeo\Identity\Fortify\UniformPasswordResetLinkFailureResponse;
use Studeo\Identity\Fortify\UpdateAccountDetailsAdapter;
use Studeo\Identity\Fortify\VerifyPasskeyWithUniformFailure;
use Studeo\Identity\Http\Middleware\AlwaysAnswerJson;
use Studeo\Identity\Http\Middleware\ConfirmPasswordInSession;
use Studeo\Identity\Http\Middleware\EndStalePendingLogin;
use Studeo\Identity\Http\Middleware\EnsureAccountIsNotRestricted;
use Studeo\Identity\Http\Middleware\EnsureRoleIsAssignable;
use Studeo\Identity\Http\Middleware\EnsureUserHasRole;
use Studeo\Identity\Http\Middleware\EnsureUserIsAdministrator;
use Studeo\Identity\Http\Middleware\EnsureUserIsNotSuspended;
use Studeo\Identity\Http\Middleware\EnsureUserIsOwner;
use Studeo\Identity\Http\Middleware\RefuseSuspendedPasswordReset;
use Studeo\Identity\Listeners\AcceptInvitationOnPasswordReset;
use Studeo\Identity\Listeners\ApplyDueEmailChangeOnLogin;
use Studeo\Identity\Listeners\CountFailedTwoFactorCode;
use Studeo\Identity\Listeners\SendSignInMethodChangedNotification;
use Studeo\Identity\Listeners\SendUsernameChangedNotification;
use Studeo\Identity\Listeners\StartPendingLogin;
use Studeo\Identity\Policies\AbilityBypass;
use Studeo\Identity\Policies\RoleAssignmentPolicy;
use Studeo\Identity\Policies\RoleManagementPolicy;
use Studeo\Identity\Policies\UserAccountPolicy;
use Studeo\Identity\Policies\UserManagementPolicy;
use Studeo\Identity\Rules\PasswordRules;
use Studeo\Identity\Services\ImagesAvatarStorage;
use Studeo\Identity\Services\UserLookupService;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Support\CredentialRateLimiters;
use Studeo\Identity\Support\PasswordBreachCheck;
use Studeo\Identity\Support\ReportingPwnedVerifier;

final class IdentityServiceProvider extends ServiceProvider
{
    private const SETUP_COMMANDS = ['package:discover', 'vendor:publish', 'identity:install'];

    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/config/identity.php',
            'identity'
        );

        Fortify::ignoreRoutes();

        $this->app->when(InstallCommand::class)
            ->needs('$screenAfterSignIn')
            ->give(fn (): string => Screens::path((string) Screens::then('login', 'store')));

        $this->app->bind(
            CreatesNewUsers::class,
            CreateNewUserAdapter::class
        );

        $this->app->bind(
            ResetsUserPasswords::class,
            ResetPasswordAdapter::class
        );

        $this->app->bind(
            UpdatesUserPasswords::class,
            ChangePasswordAdapter::class
        );

        $this->app->bind(
            UpdatesUserProfileInformation::class,
            UpdateAccountDetailsAdapter::class
        );

        $this->app->bind(
            EnableTwoFactorAuthentication::class,
            EnableTwoFactorKeepingConfirmedSecret::class
        );

        $this->app->bind(
            ConfirmPassword::class,
            ConfirmPasswordByUserKey::class
        );

        $this->app->bind(
            StorePasskey::class,
            StorePasskeyWithUniformFailure::class
        );

        $this->app->bind(
            VerifyPasskey::class,
            VerifyPasskeyWithUniformFailure::class
        );

        $this->app->bind(UserLookupContract::class, UserLookupService::class);
        $this->app->bind(AvatarStorage::class, ImagesAvatarStorage::class);

        $this->app->singleton(AuthenticateUserAction::class);
        $this->app->singleton(AbilityRegistry::class);
        $this->app->scoped(AbilityCatalogue::class);
        $this->app->scoped(AbilityBypass::class);
        $this->app->scoped(PasswordBreachCheck::class);

        $this->useTheReportingPwnedVerifier();
    }

    /**
     * The framework registers its verifier from a deferred provider that binds again when the
     * contract is first resolved, so a plain binding here would be overwritten; extending the
     * binding is applied whichever concrete class is built. A verifier the host bound itself is
     * left alone.
     */
    private function useTheReportingPwnedVerifier(): void
    {
        $this->app->extend(
            UncompromisedVerifier::class,
            fn (UncompromisedVerifier $verifier, Application $app): UncompromisedVerifier => $verifier instanceof NotPwnedVerifier
                ? new ReportingPwnedVerifier($app->make(HttpFactory::class), $app->make(PasswordRules::class)->uncompromisedTimeout())
                : $verifier,
        );
    }

    public function boot(): void
    {
        $this->ensureTwoFactorConfirmOptionIsSet();
        $this->ensureFortifyMatchesTheSessionSetup();
        $this->registerPublishingAndMigrations();
        $this->configureFortify();
        $this->registerPasskeyLoginGuard();
        $this->registerResponseBindings();
        $this->configureSessionMiddleware();
        $this->app->make(CredentialRateLimiters::class)->register();
        $this->registerAccountAbilities();
        $this->registerRoleAbilities();
        $this->registerUserManagementAbilities();
        $this->registerBypass();
        $this->registerBypassEventFlushing();
        $this->registerRoleMiddleware();
        $this->registerAdminMiddleware();
        $this->registerAssignableRoleMiddleware();
        $this->registerPendingLoginMiddleware();
        $this->registerSuspendedResetMiddleware();
        $this->registerJsonMiddleware();
        $this->registerApiConfirmationMiddleware();
        $this->registerApiMiddlewareGroup();
        Event::listen(PasswordReset::class, AcceptInvitationOnPasswordReset::class);
        Event::listen(UsernameChanged::class, SendUsernameChangedNotification::class);
        Event::listen(PasskeyRegistered::class, [SendSignInMethodChangedNotification::class, 'passkeyRegistered']);
        Event::listen(PasskeyDeleted::class, [SendSignInMethodChangedNotification::class, 'passkeyDeleted']);
        Event::listen(TwoFactorAuthenticationConfirmed::class, [SendSignInMethodChangedNotification::class, 'secondFactorEnabled']);
        Event::listen(TwoFactorAuthenticationDisabled::class, [SendSignInMethodChangedNotification::class, 'secondFactorDisabled']);
        Event::listen(RecoveryCodesGenerated::class, [SendSignInMethodChangedNotification::class, 'recoveryCodesRegenerated']);
        Event::listen(PasswordReset::class, [SendSignInMethodChangedNotification::class, 'passwordReset']);
        Event::listen(PasswordUpdatedViaController::class, [SendSignInMethodChangedNotification::class, 'passwordUpdated']);
        Event::listen(Login::class, ApplyDueEmailChangeOnLogin::class);
        Event::listen(TwoFactorAuthenticationChallenged::class, StartPendingLogin::class);
        Event::listen(TwoFactorAuthenticationFailed::class, CountFailedTwoFactorCode::class);
        $this->loadRoutesFrom(__DIR__.'/routes/identity.php');
        $this->loadRoutesFrom(__DIR__.'/routes/api.php');
    }

    private function registerBypass(): void
    {
        Gate::before(fn (Authenticatable $user, string $ability): ?bool => $this->bypass()($user, $ability));
    }

    private function registerBypassEventFlushing(): void
    {
        Event::listen(UserRoleAssigned::class, fn () => $this->bypass()->flush());
        Event::listen(UserRoleRevoked::class, fn () => $this->bypass()->flush());
        Event::listen(AdministratorHandedOver::class, fn () => $this->bypass()->flush());
        Event::listen(RoleAbilitiesMapped::class, fn () => $this->bypass()->flush());
        Event::listen(RoleDeleted::class, fn () => $this->bypass()->flush());
        Event::listen(RoleUpdated::class, fn () => $this->bypass()->flush());
    }

    private function bypass(): AbilityBypass
    {
        return app(AbilityBypass::class);
    }

    private function registerPublishingAndMigrations(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                CreateAdminCommand::class,
                ApplyEmailChangesCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/config/identity.php' => config_path('identity.php'),
            ], 'identity-config');

            $this->publishes([
                __DIR__.'/database/migrations' => database_path('migrations'),
            ], 'identity-migrations');
        }

        $this->loadMigrationsFrom(
            __DIR__.'/database/migrations'
        );
    }

    private function configureSessionMiddleware(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $kernel->appendMiddlewareToGroup('web', AuthenticateSession::class);
        $kernel->appendMiddlewareToGroup('web', EnsureUserIsNotSuspended::class);
        $kernel->appendMiddlewareToGroup('web', EnsureAccountIsNotRestricted::class);
    }

    private function registerPasskeyLoginGuard(): void
    {
        Passkeys::authorizeLoginUsing($this->app->make(RefuseSuspendedPasskeyLogin::class));
    }

    private function registerResponseBindings(): void
    {
        $this->app->singleton(
            FailedPasswordResetLinkRequestResponseContract::class,
            UniformPasswordResetLinkFailureResponse::class
        );

        $this->app->singleton(
            FailedPasswordResetResponseContract::class,
            InvalidTokenPasswordResetFailureResponse::class
        );
    }

    private function registerAccountAbilities(): void
    {
        Gate::define('identity.update-account-details', [UserAccountPolicy::class, 'updateAccountDetails']);
        Gate::define('identity.update-password', [UserAccountPolicy::class, 'updatePassword']);
        Gate::define('identity.update-profile', [UserAccountPolicy::class, 'updateProfile']);
    }

    private function registerRoleAbilities(): void
    {
        Gate::define('identity.manage-roles', [RoleManagementPolicy::class, 'manageRoles']);
        Gate::define('identity.has-role', [RoleManagementPolicy::class, 'holdsRole']);
        Gate::define('identity.assign-role', [RoleAssignmentPolicy::class, 'assignRole']);
        Gate::define('identity.show-assignment-target', [RoleAssignmentPolicy::class, 'showAssignmentTarget']);
        Gate::define('identity.list-assignable-roles', [RoleAssignmentPolicy::class, 'listAssignableRoles']);
    }

    private function registerUserManagementAbilities(): void
    {
        Gate::define('identity.suspend-user', [UserManagementPolicy::class, 'suspendUser']);
        Gate::define('identity.delete-user', [UserManagementPolicy::class, 'deleteUser']);
        Gate::define('identity.change-user-email', [UserManagementPolicy::class, 'changeUserEmail']);
    }

    private function registerRoleMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('role', EnsureUserHasRole::class);
    }

    private function registerAdminMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('identity.admin', EnsureUserIsAdministrator::class);
        $this->app->make(Router::class)->aliasMiddleware('identity.owner', EnsureUserIsOwner::class);
    }

    private function registerAssignableRoleMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('identity.assignable-role', EnsureRoleIsAssignable::class);
    }

    private function registerPendingLoginMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('identity.pending-login', EndStalePendingLogin::class);
    }

    /**
     * The middleware of every API route, in order: the answer is JSON, the host's own `api` group, the session check (it does nothing
     * without a session), then the suspension check and the restriction check, both for the guard of the API.
     */
    private function registerApiMiddlewareGroup(): void
    {
        $guard = $this->app->make(ApiRoutes::class)->guard();

        $this->app->make(Router::class)->middlewareGroup('identity.api', [
            'identity.json',
            'api',
            AuthenticateSession::class,
            EnsureUserIsNotSuspended::class.':'.$guard,
            EnsureAccountIsNotRestricted::class.':'.$guard,
        ]);
    }

    private function registerApiConfirmationMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('identity.confirm', ConfirmPasswordInSession::class);
    }

    private function registerJsonMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('identity.json', AlwaysAnswerJson::class);
    }

    private function registerSuspendedResetMiddleware(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('identity.refuse-suspended-reset', RefuseSuspendedPasswordReset::class);
    }

    private function ensureTwoFactorConfirmOptionIsSet(): void
    {
        if (! Features::enabled(Features::twoFactorAuthentication())) {
            return;
        }

        if ($this->isRunningASetupCommand()) {
            return;
        }

        if (! Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm')) {
            throw new TwoFactorConfirmationRequiredException;
        }
    }

    /**
     * Composer runs package discovery right after the package is installed, and the host publishes
     * Fortify's configuration with a publish command or lets the install command do it; all three
     * boot the application before the host can set the confirm option, so only these commands may
     * boot without it.
     */
    private function isRunningASetupCommand(): bool
    {
        return $this->app->runningInConsole() && in_array($_SERVER['argv'][1] ?? null, self::SETUP_COMMANDS, true);
    }

    private function ensureFortifyMatchesTheSessionSetup(): void
    {
        $this->ensureFortifyMiddlewareHoldsTheWebGroup();
        $this->ensureFortifyGuardIsTheDefaultForDatabaseSessions();
    }

    private function ensureFortifyMiddlewareHoldsTheWebGroup(): void
    {
        if (! in_array('web', (array) config('fortify.middleware', ['web']), true)) {
            throw new FortifyMiddlewareGroupMissingException;
        }
    }

    private function ensureFortifyGuardIsTheDefaultForDatabaseSessions(): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        $fortifyGuard = config('fortify.guard') ?? config('auth.defaults.guard');

        if ($fortifyGuard !== config('auth.defaults.guard')) {
            throw new FortifyGuardMismatchException;
        }
    }

    private function configureFortify(): void
    {
        Fortify::authenticateUsing($this->app->make(AuthenticateUsingAdapter::class));

        config([
            'fortify.views' => false,
            'fortify.username' => 'login_identifier',
            'fortify.lowercase_usernames' => true,
            // Keep Fortify's inner LoginRateLimiter pipeline step active (decision 80).
            'fortify.limiters.login' => null,
        ]);

        // Without views Fortify sends a user who has reset the password to the home page, and a guest from there to the sign-in without the status line.
        // The target is the sign-in screen, unless the host named another.
        if (config('fortify.redirects.password-reset') === null) {
            config(['fortify.redirects.password-reset' => Screens::path('login')]);
        }
    }
}
