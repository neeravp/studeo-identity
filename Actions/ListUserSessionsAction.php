<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Data\SessionData;
use Studeo\Identity\Exceptions\UnsupportedSessionDriverException;
use Studeo\Identity\Support\UserAgentLabel;
use Studeo\Identity\Support\UserSessions;

final class ListUserSessionsAction
{
    private const int LIMIT = 100;

    public function __construct(
        private readonly UserSessions $userSessions,
    ) {}

    /**
     * @return list<SessionData>
     */
    public function __invoke(Authenticatable $actor, Model $user, ?string $currentSessionId = null): array
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        if (! $this->userSessions->isDatabaseDriver()) {
            throw new UnsupportedSessionDriverException;
        }

        $rows = $this->userSessions->activeFor($user, self::LIMIT);

        return $this->toSessionDataList($rows, $currentSessionId);
    }

    /**
     * @param  list<array{id: string, ip_address: ?string, user_agent: ?string, last_activity: int}>  $rows
     * @return list<SessionData>
     */
    private function toSessionDataList(array $rows, ?string $currentSessionId): array
    {
        $list = [];

        foreach ($rows as $row) {
            $list[] = new SessionData(
                id: hash('sha256', $row['id']),
                ipAddress: $row['ip_address'],
                userAgent: $row['user_agent'],
                label: UserAgentLabel::of($row['user_agent']),
                lastActivity: $row['last_activity'],
                isCurrentDevice: $this->isCurrentDevice($row['id'], $currentSessionId),
            );
        }

        return $list;
    }

    private function isCurrentDevice(string $sessionId, ?string $currentSessionId): bool
    {
        return $currentSessionId !== null && $sessionId === $currentSessionId;
    }
}
