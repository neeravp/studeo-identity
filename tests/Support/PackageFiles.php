<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use RuntimeException;

final class PackageFiles
{
    // The scan runs only where git cannot; entries below are generated folders and files.
    private const array SKIPPED = [
        'vendor',
        'node_modules',
        '.git',
        '.pest',
        'composer.lock',
        '.phpunit.result.cache',
        '.DS_Store',
    ];

    /**
     * @return list<string>
     */
    public static function tracked(string $pathspec = '*', ?string $root = null): array
    {
        $resolvedRoot = $root ?? dirname(__DIR__, 2);
        $cleanPathspec = trim($pathspec, "'\"");

        $gitResult = self::queryGit($resolvedRoot, $cleanPathspec);
        if ($gitResult !== null) {
            sort($gitResult, SORT_STRING);

            return $gitResult;
        }

        return self::scan($resolvedRoot, $cleanPathspec);
    }

    /**
     * @return list<string>
     */
    public static function trackedOrFail(string $pathspec = '*', ?string $root = null): array
    {
        $files = self::tracked($pathspec, $root);
        if (count($files) === 0) {
            throw new RuntimeException("no package files found for {$pathspec}");
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    public static function scan(string $root, string $pathspec): array
    {
        $cleanPathspec = trim($pathspec, "'\"");
        $realRoot = realpath($root) ?: $root;
        $files = [];

        self::collectFiles($realRoot, $realRoot, $cleanPathspec, $files);
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @return list<string>|null
     */
    private static function queryGit(string $root, string $pathspec): ?array
    {
        $escapedRoot = escapeshellarg($root);
        $escapedPathspec = escapeshellarg($pathspec);
        $output = [];
        $resultCode = 1;

        exec("git -C {$escapedRoot} ls-files {$escapedPathspec} 2>/dev/null", $output, $resultCode);

        if ($resultCode !== 0) {
            return null;
        }

        return array_values(array_filter($output, fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  list<string>  $files
     */
    private static function collectFiles(string $dir, string $root, string $pathspec, array &$files): void
    {
        $entries = scandir($dir) ?: [];

        foreach ($entries as $entry) {
            if (self::shouldSkipEntry($entry)) {
                continue;
            }

            $fullPath = $dir.'/'.$entry;
            if (is_dir($fullPath)) {
                self::collectFiles($fullPath, $root, $pathspec, $files);

                continue;
            }

            $relative = ltrim(substr($fullPath, strlen($root)), '/');
            if (fnmatch($pathspec, $relative)) {
                $files[] = $relative;
            }
        }
    }

    private static function shouldSkipEntry(string $entry): bool
    {
        return in_array($entry, ['.', '..'], true) || in_array($entry, self::SKIPPED, true);
    }
}
