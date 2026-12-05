<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

use Illuminate\Validation\Rule;
use Studeo\Identity\Support\InvitationStatus;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Support\UserListLimits;
use Studeo\Identity\Support\UserListSorts;
use Studeo\Identity\Support\UserStatus;

/**
 * The rules for the parameters of the administrator's user list. Anything unknown is refused.
 */
final class UserListRules
{
    public function __construct(
        private UserListSorts $sorts,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['required', 'integer', 'min:1', 'max:'.UserListLimits::MAXIMUM_PAGE],
            'per_page' => ['required', 'integer', 'min:1', 'max:'.UserListLimits::MAXIMUM_PER_PAGE],
            'sort' => ['required', Rule::in($this->sorts->accepted())],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'invitation' => ['nullable', Rule::enum(InvitationStatus::class)],
            'role' => ['nullable', 'string', Rule::exists(Tables::name('roles'), 'slug')],
            'q' => ['nullable', 'string', 'min:'.UserListLimits::MINIMUM_SEARCH_LENGTH, 'max:'.UserListLimits::MAXIMUM_SEARCH_LENGTH],
        ];
    }
}
