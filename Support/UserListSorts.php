<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use InvalidArgumentException;

/**
 * The orders the administrator's user list offers: a public name for each column. A leading minus on
 * a name asks for the descending order. No column name comes from a request.
 */
final class UserListSorts
{
    public const string DEFAULT = 'name';

    /**
     * Every value a request may give: each name and each name with a leading minus.
     *
     * @return list<string>
     */
    public function accepted(): array
    {
        $names = array_keys($this->columns());

        return array_merge($names, array_map(fn (string $name): string => '-'.$name, $names));
    }

    /**
     * @return array{0: string, 1: bool} the public name and whether the order is descending
     */
    public function split(string $sort): array
    {
        return [ltrim($sort, '-'), str_starts_with($sort, '-')];
    }

    /**
     * The column, qualified by its table, behind a public name.
     */
    public function columnFor(string $name): string
    {
        return $this->columns()[$name] ?? throw new InvalidArgumentException("Unknown sort [{$name}].");
    }

    /**
     * @return array<string, string>
     */
    private function columns(): array
    {
        $users = UserKey::model()->getTable();
        $profiles = Tables::name('user_profiles');

        return [
            'name' => "{$users}.name",
            'username' => "{$profiles}.username",
            'email' => "{$users}.email",
            'created_at' => "{$users}.created_at",
        ];
    }
}
