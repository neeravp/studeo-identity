<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class UserSessions
{
    public function endSessions(Model $user): void
    {
        if (! $this->isDatabaseDriver()) {
            return;
        }

        $connection = $this->resolveConnection();
        $table = $this->resolveTable();

        DB::connection($connection)->table($table)->where('user_id', $user->getKey())->delete();
    }

    public function endOtherSessions(Model $user, ?string $currentSessionId): void
    {
        $connection = $this->resolveConnection();
        $table = $this->resolveTable();

        $query = DB::connection($connection)->table($table)->where('user_id', $user->getKey());

        if ($currentSessionId !== null) {
            $query->where('id', '!=', $currentSessionId);
        }

        $query->delete();
    }

    public function clearRememberToken(Model $user): void
    {
        if (! ($user instanceof Authenticatable)) {
            return;
        }

        $column = $user->getRememberTokenName();

        if (! $this->isNonEmptyString($column)) {
            return;
        }

        $user->setAttribute($column, null);
        $user->save();
    }

    /**
     * @return list<array{id: string, ip_address: ?string, user_agent: ?string, last_activity: int}>
     */
    public function activeFor(Model $user, int $limit): array
    {
        $connection = $this->resolveConnection();
        $table = $this->resolveTable();

        /** @var list<array{id: string, ip_address: ?string, user_agent: ?string, last_activity: int}> $rows */
        $rows = DB::connection($connection)
            ->table($table)
            ->where('user_id', $user->getKey())
            ->orderByDesc('last_activity')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'ip_address' => $row->ip_address !== null ? (string) $row->ip_address : null,
                'user_agent' => $row->user_agent !== null ? (string) $row->user_agent : null,
                'last_activity' => (int) $row->last_activity,
            ])
            ->all();

        return $rows;
    }

    public function isDatabaseDriver(): bool
    {
        return config('session.driver') === 'database';
    }

    private function resolveConnection(): ?string
    {
        $connection = config('session.connection');

        return is_string($connection) ? $connection : null;
    }

    private function resolveTable(): string
    {
        $table = config('session.table', 'sessions');

        return is_string($table) ? $table : 'sessions';
    }

    private function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }
}
