<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\EmailChangeCancelled;
use Studeo\Identity\Exceptions\EmailChangeNotPendingException;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Support\UserSessions;

final class DiscardEmailChangeAction
{
    public function __construct(
        private readonly UserSessions $userSessions,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): void
    {
        Gate::forUser($actor)->authorize('identity.update-account-details', $user);

        $newEmail = DB::transaction(function () use ($user, $currentSessionId): string {
            $change = PendingEmailChange::query()
                ->pending()
                ->forUser($user)
                ->lockForUpdate()
                ->first() ?? throw new EmailChangeNotPendingException;

            $change->delete();

            if ($this->userSessions->isDatabaseDriver()) {
                $this->userSessions->endOtherSessions($user, $currentSessionId);
            }

            $this->userSessions->clearRememberToken($user);

            return $change->new_email;
        });

        event(new EmailChangeCancelled($user->getKey(), $newEmail));
    }
}
