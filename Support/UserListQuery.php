<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Builds the query of the administrator's user list on the host's user model, joined to the profile
 * table: a user who has no profile row is still listed, as an active user with no invitation.
 * Every value reaches the query as a bound parameter or as a column from `UserListSorts`.
 */
final class UserListQuery
{
    /**
     * @return Builder<Model>
     */
    public function build(UserListCriteria $criteria): Builder
    {
        $query = $this->buildJoinedQuery();

        $this->filterByStatus($query, $criteria->status);
        $this->filterByInvitation($query, $criteria->invitation);
        $this->filterByRole($query, $criteria->role);
        $this->filterBySearch($query, $criteria->search);

        return $this->order($query, $criteria);
    }

    /**
     * @return Builder<Model>
     */
    private function buildJoinedQuery(): Builder
    {
        $users = UserKey::model();
        $profiles = Tables::name('user_profiles');

        return $users->newQuery()
            ->select($users->getTable().'.*')
            ->leftJoin($profiles, "{$profiles}.user_id", '=', $users->getQualifiedKeyName());
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function filterByStatus(Builder $query, ?UserStatus $status): void
    {
        if ($status === null) {
            return;
        }

        $suspendedAt = $this->profileColumn('suspended_at');

        $query->where(match ($status) {
            UserStatus::Active => fn (Builder $group): Builder => $group->whereNull($suspendedAt),
            UserStatus::Suspended => fn (Builder $group): Builder => $group->whereNotNull($suspendedAt),
        });
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function filterByInvitation(Builder $query, ?InvitationStatus $invitation): void
    {
        if ($invitation === null) {
            return;
        }

        $invitedAt = $this->profileColumn('invited_at');
        $acceptedAt = $this->profileColumn('invitation_accepted_at');

        $query->where(match ($invitation) {
            InvitationStatus::None => fn (Builder $group): Builder => $group->whereNull($invitedAt),
            InvitationStatus::Pending => fn (Builder $group): Builder => $group->whereNotNull($invitedAt)->whereNull($acceptedAt),
            InvitationStatus::Accepted => fn (Builder $group): Builder => $group->whereNotNull($acceptedAt),
        });
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function filterByRole(Builder $query, ?string $role): void
    {
        if ($role === null) {
            return;
        }

        $query->whereIn(UserKey::model()->getQualifiedKeyName(), fn (QueryBuilder $holders): QueryBuilder => $this->selectHoldersOf($holders, $role));
    }

    private function selectHoldersOf(QueryBuilder $holders, string $role): QueryBuilder
    {
        $pivot = Tables::name('role_user');
        $roles = Tables::name('roles');

        return $holders->select("{$pivot}.user_id")
            ->from($pivot)
            ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
            ->where("{$roles}.slug", $role);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function filterBySearch(Builder $query, ?string $search): void
    {
        if ($search === null) {
            return;
        }

        $pattern = $this->buildLikePattern($search);

        $query->where(fn (Builder $group) => $this->matchAnySearchColumn($group, $pattern));
    }

    /**
     * @param  Builder<Model>  $group
     */
    private function matchAnySearchColumn(Builder $group, string $pattern): void
    {
        $users = UserKey::model()->getTable();

        foreach (["{$users}.name", "{$users}.email", $this->profileColumn('username')] as $column) {
            $group->orWhereLike($column, $pattern);
        }
    }

    /**
     * The search text as a pattern that matches it literally anywhere: PostgreSQL and MySQL both
     * read a backslash as the escape of `%` and `_`. The comparison ignores case.
     */
    private function buildLikePattern(string $search): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function order(Builder $query, UserListCriteria $criteria): Builder
    {
        return $query
            ->orderBy($criteria->sortColumn, $criteria->descending ? 'desc' : 'asc')
            ->orderBy(UserKey::model()->getQualifiedKeyName());
    }

    private function profileColumn(string $column): string
    {
        return Tables::name('user_profiles').'.'.$column;
    }
}
