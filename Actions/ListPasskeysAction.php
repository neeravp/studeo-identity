<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Studeo\Identity\Data\PasskeyData;

/**
 * The passkeys of a user, oldest first: the name, when it was made and when it was last used. It writes nothing and shows no key material.
 */
final class ListPasskeysAction
{
    /**
     * @return list<PasskeyData>
     */
    public function __invoke(Authenticatable $actor, Model $user): array
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $passkeys = Passkeys::passkeyModel()::query()
            ->where('user_id', $user->getKey())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return $passkeys->map(fn (Passkey $passkey): PasskeyData => new PasskeyData(
            id: (string) $passkey->id,
            name: $passkey->name,
            createdAt: $passkey->created_at?->toIso8601String(),
            lastUsedAt: $passkey->last_used_at?->toIso8601String(),
        ))->values()->all();
    }
}
