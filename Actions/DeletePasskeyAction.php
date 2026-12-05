<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use RuntimeException;

/**
 * Removes one passkey of the user. A passkey that does not exist, or that belongs to someone else, is a `ModelNotFoundException` (the same answer for both,
 * so that a caller learns nothing about the passkeys of others). The Action of Laravel Passkeys does the deleting.
 */
final class DeletePasskeyAction
{
    public function __construct(
        private readonly DeletePasskey $delete,
    ) {}

    /**
     * @throws ModelNotFoundException
     */
    public function __invoke(Authenticatable $actor, Model $user, string $passkeyId): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        if (! $user instanceof PasskeyUser) {
            throw new RuntimeException('The user model must implement the PasskeyUser contract.');
        }

        $passkey = Passkeys::passkeyModel()::query()
            ->where('user_id', $user->getKey())
            ->whereKey($passkeyId)
            ->firstOrFail();

        ($this->delete)($user, $passkey);
    }
}
