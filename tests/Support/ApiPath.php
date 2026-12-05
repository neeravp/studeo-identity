<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

/**
 * The path of a route of Identity that answers JSON, so that the tests name it in one place.
 */
final class ApiPath
{
    /**
     * A path as a request names it: it starts with a slash.
     */
    public static function of(string $path): string
    {
        return '/'.self::prefix().$path;
    }

    /**
     * A route URI as the router keeps it: it has no slash in front.
     */
    public static function uri(string $uri): string
    {
        return self::prefix().'/'.$uri;
    }

    /**
     * The default prefix of the configuration; a dataset names its paths before the application exists, so the helper cannot read the key.
     */
    private static function prefix(): string
    {
        return 'api';
    }
}
