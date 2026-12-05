<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * Brings a role slug that comes from outside to the form in which slugs are
 * stored and compared: trimmed and in lower case. It does not turn text into a
 * slug (that is what Illuminate\Support\Str::slug does): a value that is not a
 * valid slug stays invalid and the slug rule refuses it.
 */
final class Slug
{
    public static function normalize(string $slug): string
    {
        return strtolower(trim($slug));
    }

    public static function isNormalized(string $slug): bool
    {
        return $slug === self::normalize($slug);
    }
}
