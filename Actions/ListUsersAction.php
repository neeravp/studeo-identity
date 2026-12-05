<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Data\AdminUserListItemData;
use Studeo\Identity\Data\UserListInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\UserListRules;
use Studeo\Identity\Support\InvitationStatus;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\UserListCriteria;
use Studeo\Identity\Support\UserListQuery;
use Studeo\Identity\Support\UserListSorts;
use Studeo\Identity\Support\UserStatus;

final class ListUsersAction
{
    public function __construct(
        private UserListSorts $sorts,
        private UserListRules $rules,
        private UserListQuery $query,
        private DescribeUserAction $describer,
    ) {}

    /**
     * @return LengthAwarePaginator<int, AdminUserListItemData>
     */
    public function __invoke(Authenticatable $actor, UserListInput $input): LengthAwarePaginator
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->validate($input);

        $page = $this->query->build($this->buildCriteria($input))
            ->paginate($input->perPage, ['*'], 'page', $input->page);

        return $this->describePage($actor, $page);
    }

    private function validate(UserListInput $input): void
    {
        Validator::make($this->parameters($input), $this->rules->rules())->validate();
    }

    /**
     * @return array<string, mixed>
     */
    private function parameters(UserListInput $input): array
    {
        return [
            'page' => $input->page,
            'per_page' => $input->perPage,
            'sort' => $input->sort,
            'status' => $input->status,
            'invitation' => $input->invitation,
            'role' => $this->normalizeRole($input->role),
            'q' => $this->trimSearch($input->search),
        ];
    }

    private function buildCriteria(UserListInput $input): UserListCriteria
    {
        [$name, $descending] = $this->sorts->split($input->sort);

        return new UserListCriteria(
            sortColumn: $this->sorts->columnFor($name),
            descending: $descending,
            status: UserStatus::tryFrom((string) $input->status),
            invitation: InvitationStatus::tryFrom((string) $input->invitation),
            role: $this->normalizeRole($input->role),
            search: $this->trimSearch($input->search),
        );
    }

    private function normalizeRole(?string $role): ?string
    {
        return $role === null || trim($role) === '' ? null : Slug::normalize($role);
    }

    private function trimSearch(?string $search): ?string
    {
        return $search === null || trim($search) === '' ? null : trim($search);
    }

    /**
     * @param  LengthAwarePaginator<int, Model>  $page
     * @return LengthAwarePaginator<int, AdminUserListItemData>
     */
    private function describePage(Authenticatable $actor, LengthAwarePaginator $page): LengthAwarePaginator
    {
        $items = $this->describeUsers($actor, array_values($page->items()));

        return new LengthAwarePaginator($items, $page->total(), $page->perPage(), $page->currentPage());
    }

    /**
     * @param  list<Model>  $users
     * @return list<AdminUserListItemData>
     */
    private function describeUsers(Authenticatable $actor, array $users): array
    {
        $keys = array_map(fn (Model $user): int|string => $user->getKey(), $users);
        $profiles = UserProfile::keyedByUser($keys);
        $items = [];

        Role::preloadFor($actor instanceof Model ? [$actor, ...$users] : $users);

        foreach ($users as $user) {
            $key = (string) $user->getKey();
            $items[] = ($this->describer)($actor, $user, $profiles[$key] ?? null, Role::slugsHeldBy($user));
        }

        return $items;
    }
}
