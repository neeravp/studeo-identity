<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use InvalidArgumentException;

final class Tables
{
    /**
     * @var list<string>
     */
    public const array KEYS = [
        'roles',
        'role_user',
        'user_profiles',
        'username_reservations',
        'role_ability',
        'pending_email_changes',
    ];

    /**
     * The longest name of an index or a foreign key that MySQL accepts.
     */
    public const int MAX_INDEX_NAME_LENGTH = 64;

    public static function name(string $key): string
    {
        if (! in_array($key, self::KEYS, true)) {
            $known = implode(', ', self::KEYS);
            throw new InvalidArgumentException("Unknown table key [{$key}], available keys are: {$known}");
        }

        $prefix = (string) config('identity.table_prefix', 'identity_');
        $suffix = (string) config("identity.tables.{$key}", $key);

        return $prefix.$suffix;
    }

    /**
     * The name of an index or a foreign key of a package table. It is the name Laravel would
     * choose, unless that is longer than a database accepts: then the name is cut and ends in a
     * hash of the full name, so that it stays the same on every run and differs between tables.
     *
     * @param  list<string>  $columns
     * @param  'unique'|'index'|'foreign'  $type
     */
    public static function indexName(string $key, array $columns, string $type): string
    {
        $full = str_replace(['-', '.'], '_', strtolower(self::name($key).'_'.implode('_', $columns).'_'.$type));

        if (strlen($full) <= self::MAX_INDEX_NAME_LENGTH) {
            return $full;
        }

        $hash = substr(sha1($full), 0, 8);

        return substr($full, 0, self::MAX_INDEX_NAME_LENGTH - strlen($hash) - 1).'_'.$hash;
    }
}
