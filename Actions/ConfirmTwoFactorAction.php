<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;

/**
 * Confirms the secret with a code from the authenticator application. A wrong, expired or already used code is a validation error under `code`, in the
 * error bag `confirmTwoFactorAuthentication` (the bag of Fortify's action).
 */
final class ConfirmTwoFactorAction
{
    public function __construct(
        private readonly ConfirmTwoFactorAuthentication $confirm,
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(Authenticatable $actor, Model $user, string $code): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        ($this->confirm)($user, $code);
    }
}
