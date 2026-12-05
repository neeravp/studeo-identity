<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Studeo\Identity\Http\Controllers\AbilityIndexController;
use Studeo\Identity\Http\Controllers\AssignableRoleIndexController;
use Studeo\Identity\Http\Controllers\AssignUserRoleController;
use Studeo\Identity\Http\Controllers\ChangeUserEmailController;
use Studeo\Identity\Http\Controllers\CreateAdminUserController;
use Studeo\Identity\Http\Controllers\DeleteAccountController;
use Studeo\Identity\Http\Controllers\DeleteUserController;
use Studeo\Identity\Http\Controllers\DiscardEmailChangeController;
use Studeo\Identity\Http\Controllers\HandOverAdministratorController;
use Studeo\Identity\Http\Controllers\ListEmailChangesController;
use Studeo\Identity\Http\Controllers\ListUsersController;
use Studeo\Identity\Http\Controllers\ListUserSessionsController;
use Studeo\Identity\Http\Controllers\LogoutOtherSessionsController;
use Studeo\Identity\Http\Controllers\PasskeyListController;
use Studeo\Identity\Http\Controllers\ReinstateUserController;
use Studeo\Identity\Http\Controllers\RemoveAvatarController;
use Studeo\Identity\Http\Controllers\ResendInvitationController;
use Studeo\Identity\Http\Controllers\RevokeUserRoleController;
use Studeo\Identity\Http\Controllers\RoleAbilitiesSyncController;
use Studeo\Identity\Http\Controllers\RoleDestroyController;
use Studeo\Identity\Http\Controllers\RoleIndexController;
use Studeo\Identity\Http\Controllers\RoleShowController;
use Studeo\Identity\Http\Controllers\RoleStoreController;
use Studeo\Identity\Http\Controllers\RoleUpdateController;
use Studeo\Identity\Http\Controllers\ShowProfileController;
use Studeo\Identity\Http\Controllers\ShowUserController;
use Studeo\Identity\Http\Controllers\SuspendUserController;
use Studeo\Identity\Http\Controllers\UpdateAvatarController;
use Studeo\Identity\Http\Controllers\UpdateProfileController;
use Studeo\Identity\Http\Controllers\UpdateUsernameController;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Support\CredentialRateLimiters;
use Studeo\Identity\Support\RouteGroups;

$limiters = app(CredentialRateLimiters::class);
$accountUpdateLimiter = $limiters->name('account_update');
$usernameChangeLimiter = $limiters->name('username_change');
$sensitiveLimiter = $limiters->name('sensitive');
$adminLimiter = $limiters->name('admin');

$routeGroups = app(RouteGroups::class);
$apiRoutes = app(ApiRoutes::class);
$confirmMiddleware = $apiRoutes->confirmation();

Route::group(['prefix' => $apiRoutes->prefix(), 'middleware' => ['identity.api']], function () use (
    $accountUpdateLimiter,
    $usernameChangeLimiter,
    $sensitiveLimiter,
    $adminLimiter,
    $confirmMiddleware,
    $routeGroups,
    $apiRoutes,
): void {
    $authMiddleware = 'auth:'.$apiRoutes->guard();

    if ($routeGroups->enabled('api.account')) {
        if (Features::enabled(Features::passkeys())) {
            Route::get('/identity/passkeys', PasskeyListController::class)
                ->middleware([$authMiddleware, "throttle:{$accountUpdateLimiter}"])
                ->name('identity.passkeys.index');
        }

        Route::get('/identity/profile', ShowProfileController::class)
            ->middleware([$authMiddleware, "throttle:{$accountUpdateLimiter}"])
            ->name('identity.profile.show');

        Route::patch('/identity/profile', UpdateProfileController::class)
            ->middleware([$authMiddleware, "throttle:{$accountUpdateLimiter}"])
            ->name('identity.profile.update');

        Route::post('/identity/profile/avatar', UpdateAvatarController::class)
            ->middleware([$authMiddleware, "throttle:{$accountUpdateLimiter}"])
            ->name('identity.profile.avatar.update');

        Route::delete('/identity/profile/avatar', RemoveAvatarController::class)
            ->middleware([$authMiddleware, "throttle:{$accountUpdateLimiter}"])
            ->name('identity.profile.avatar.destroy');

        Route::put('/identity/username', UpdateUsernameController::class)
            ->middleware([
                $authMiddleware,
                $confirmMiddleware,
                "throttle:{$usernameChangeLimiter}",
            ])
            ->name('identity.username.update');

        Route::get('/identity/sessions', ListUserSessionsController::class)
            ->middleware([$authMiddleware, "throttle:{$accountUpdateLimiter}"])
            ->name('identity.sessions.index');

        Route::post('/identity/sessions/logout-others', LogoutOtherSessionsController::class)
            ->middleware([
                $authMiddleware,
                $confirmMiddleware,
                "throttle:{$sensitiveLimiter}",
            ])
            ->name('identity.sessions.destroy-others');

        Route::delete('/identity/account', DeleteAccountController::class)
            ->middleware([
                $authMiddleware,
                $confirmMiddleware,
                "throttle:{$sensitiveLimiter}",
            ])
            ->name('identity.account.destroy');

        Route::delete('/identity/email-change', DiscardEmailChangeController::class)
            ->middleware([
                $authMiddleware,
                $confirmMiddleware,
                "throttle:{$sensitiveLimiter}",
            ])
            ->name('identity.email-change.destroy');
    }

    if ($routeGroups->enabled('api.admin')) {
        Route::post('/identity/admin/users', CreateAdminUserController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.store');

        Route::post('/identity/admin/users/{user}/invitation', ResendInvitationController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.invitation.resend');

        Route::post('/identity/owner/handover', HandOverAdministratorController::class)
            ->middleware([
                $authMiddleware,
                'identity.owner',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.owner.handover');

        Route::post('/identity/admin/users/{user}/suspension', SuspendUserController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.suspend');

        Route::post('/identity/admin/users/{user}/reinstatement', ReinstateUserController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.reinstate');

        Route::delete('/identity/admin/users/{user}', DeleteUserController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.destroy');

        Route::put('/identity/admin/users/{user}/email', ChangeUserEmailController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$sensitiveLimiter}",
            ])
            ->name('identity.admin.users.email.update');

        Route::get('/identity/admin/users/{user}/email-changes', ListEmailChangesController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.email-changes.index');

        Route::get('/identity/admin/users', ListUsersController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.index');

        Route::get('/identity/admin/users/{user}', ShowUserController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.users.show');

        Route::get('/identity/admin/roles', RoleIndexController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.roles.index');

        Route::get('/identity/admin/roles/{role}', RoleShowController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.roles.show');

        Route::get('/identity/admin/abilities', AbilityIndexController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.abilities.index');

        Route::post('/identity/admin/roles', RoleStoreController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.roles.store');

        Route::patch('/identity/admin/roles/{role}', RoleUpdateController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.roles.update');

        Route::delete('/identity/admin/roles/{role}', RoleDestroyController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.roles.destroy');

        Route::put('/identity/admin/roles/{role}/abilities', RoleAbilitiesSyncController::class)
            ->middleware([
                $authMiddleware,
                'identity.admin',
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.admin.roles.abilities.sync');

        Route::put('/identity/users/{user}/roles/{role}', AssignUserRoleController::class)
            ->middleware([
                $authMiddleware,
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
                'identity.assignable-role',
            ])
            ->name('identity.users.roles.assign');

        Route::delete('/identity/users/{user}/roles/{role}', RevokeUserRoleController::class)
            ->middleware([
                $authMiddleware,
                $confirmMiddleware,
                "throttle:{$adminLimiter}",
                'identity.assignable-role',
            ])
            ->name('identity.users.roles.revoke');

        Route::get('/identity/assignable-roles', AssignableRoleIndexController::class)
            ->middleware([
                $authMiddleware,
                "throttle:{$adminLimiter}",
            ])
            ->name('identity.assignable-roles.index');
    }
});
