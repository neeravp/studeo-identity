<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\EmailChangeData;
use Studeo\Identity\Models\PendingEmailChange;

final class ListEmailChangesAction
{
    /**
     * @return list<EmailChangeData>
     */
    public function __invoke(Authenticatable $actor, Model $user): array
    {
        Gate::forUser($actor)->authorize('identity.change-user-email', $user);

        return PendingEmailChange::query()
            ->applied()
            ->forUser($user)
            ->orderByDesc('applied_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PendingEmailChange $change): EmailChangeData => new EmailChangeData(
                oldEmail: $change->old_email,
                newEmail: $change->new_email,
                changedAt: (string) $change->applied_at?->toIso8601String(),
            ))
            ->values()
            ->all();
    }
}
