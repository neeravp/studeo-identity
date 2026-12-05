<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Studeo\Identity\Support\UserKey;

final class EmailRules
{
    /**
     * The address as Identity stores it: trimmed and in lower case.
     */
    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * The format of an address, without the question whether it is taken: for a field that is checked as the user types.
     *
     * @return list<mixed>
     */
    public static function format(): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
        ];
    }

    /**
     * The format of an address and the rule that no user has it: for the Action that saves a new user.
     *
     * @return list<mixed>
     */
    public static function forNewUser(): array
    {
        return [...self::format(), self::uniqueEmail()];
    }

    /**
     * The format of an address and the rule that no other user has it: for the Action that changes the address of a user.
     *
     * @return list<mixed>
     */
    public static function forUser(Model $user): array
    {
        return [...self::format(), self::uniqueEmail()->ignore($user->getKey())];
    }

    private static function uniqueEmail(): Unique
    {
        return Rule::unique(UserKey::model()->getTable(), 'email');
    }
}
