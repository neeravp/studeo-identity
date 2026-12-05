<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;
use Studeo\Identity\Models\PendingEmailChange;

final class ConfirmEmailChangeAction
{
    public function __construct(
        private readonly ApplyEmailChangeAction $apply,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, int|string $changeId): void
    {
        Gate::forUser($actor)->authorize('identity.update-account-details', $user);

        DB::transaction(function () use ($user, $changeId): void {
            $change = PendingEmailChange::query()
                ->pending()
                ->forUser($user)
                ->whereKey($changeId)
                ->lockForUpdate()
                ->first() ?? throw new EmailChangeNotPendingException;

            if ($change->confirmed_at !== null) {
                return;
            }

            $now = now();

            $change->forceFill([
                'confirmed_at' => $now,
                'apply_after' => $now->copy()->addHours((int) config('identity.email_change.cooling_off_hours')),
            ])->save();
        });

        ($this->apply)($changeId);
    }
}
