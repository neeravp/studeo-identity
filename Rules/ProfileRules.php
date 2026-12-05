<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

final class ProfileRules
{
    /**
     * The rules of the biography.
     *
     * @return list<string>
     */
    public static function bio(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:1000'];
    }

    /**
     * The rules of the phone number.
     *
     * @return list<string>
     */
    public static function phone(): array
    {
        return ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9\s().-]+$/'];
    }

    /**
     * The rules of the time zone.
     *
     * @return list<string>
     */
    public static function timezone(): array
    {
        return ['sometimes', 'nullable', 'string', 'timezone', 'max:100'];
    }
}
