<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Studeo\Identity\Actions\ListUsersAction;
use Studeo\Identity\Data\AdminUserListItemData;
use Studeo\Identity\Http\Requests\ListUsersRequest;

final class ListUsersController
{
    public function __invoke(ListUsersRequest $request, Authenticatable $actor, ListUsersAction $action): JsonResponse
    {
        $input = $request->toInput();
        $page = $action($actor, $input)
            ->withPath(route('identity.admin.users.index'))
            ->appends($request->validated());

        return response()->json([
            'data' => $page->items(),
            'meta' => $this->describeMeta($page, $input->sort),
            'links' => $this->describeLinks($page),
        ]);
    }

    /**
     * @param  LengthAwarePaginator<int, AdminUserListItemData>  $page
     * @return array<string, int|string>
     */
    private function describeMeta(LengthAwarePaginator $page, string $sort): array
    {
        return [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'sort' => $sort,
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, AdminUserListItemData>  $page
     * @return array<string, string|null>
     */
    private function describeLinks(LengthAwarePaginator $page): array
    {
        return [
            'first' => $page->url(1),
            'last' => $page->url($page->lastPage()),
            'prev' => $page->previousPageUrl(),
            'next' => $page->nextPageUrl(),
        ];
    }
}
