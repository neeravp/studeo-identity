<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Events\OtherDevicesLoggedOut;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;
use Studeo\Identity\Support\UserSessions;

final class LogoutOtherSessionsAction
{
    public function __construct(
        private readonly UserSessions $userSessions,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        if (! $this->userSessions->isDatabaseDriver()) {
            throw new UnsupportedSessionDriverException;
        }

        DB::transaction(function () use ($user, $currentSessionId): void {
            $this->userSessions->endOtherSessions($user, $currentSessionId);
            $this->userSessions->clearRememberToken($user);
        });

        event(new OtherDevicesLoggedOut($user->getKey()));
    }
}
