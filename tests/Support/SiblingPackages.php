<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Studeo\Identity\Support\FrontendCatalogue;

/**
 * Judges the first-party packages that the package declares: each must be installed, must not
 * require Identity (so the dependency points one way), and must not be a frontend.
 */
final class SiblingPackages
{
    /**
     * @param  array<string, string>  $files  path => source of the files to check
     * @return list<string>
     */
    public static function violations(array $files, string $root): array
    {
        $violations = self::dependencyViolations($root);
        $namespaces = self::declaredNamespaces($root);

        foreach ($files as $file => $content) {
            foreach (self::importedSiblingNamespaces($content) as $namespace) {
                if (! in_array($namespace, $namespaces, true)) {
                    $violations[] = "{$file} imports {$namespace}, which no declared first-party package provides";
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function dependencyViolations(string $root): array
    {
        $violations = [];
        $frontends = array_map(fn ($frontend): string => $frontend->package, (new FrontendCatalogue)->all());

        foreach (self::declaredPackages($root) as $package) {
            if (in_array($package, $frontends, true)) {
                $violations[] = "{$package} is a frontend and Identity may not depend on it";
            }

            if (array_key_exists('studeo/identity', self::requirementsOf($root, $package))) {
                $violations[] = "{$package} requires studeo/identity, so Identity may not depend on it";
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function declaredPackages(string $root): array
    {
        $require = self::readJson($root.'/composer.json')['require'] ?? [];

        return array_values(array_filter(
            array_keys(is_array($require) ? $require : []),
            fn (string $name): bool => str_starts_with($name, 'studeo/'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function requirementsOf(string $root, string $package): array
    {
        $require = self::readJson($root.'/vendor/'.$package.'/composer.json')['require'] ?? [];

        return is_array($require) ? $require : [];
    }

    /**
     * @return list<string>
     */
    private static function declaredNamespaces(string $root): array
    {
        $namespaces = [];

        foreach (self::declaredPackages($root) as $package) {
            $psr4 = self::readJson($root.'/vendor/'.$package.'/composer.json')['autoload']['psr-4'] ?? [];

            foreach (array_keys(is_array($psr4) ? $psr4 : []) as $namespace) {
                $namespaces[] = rtrim((string) $namespace, '\\');
            }
        }

        return $namespaces;
    }

    /**
     * @return list<string> the first two segments of each `use Studeo\Name\...` that is not Identity's own
     */
    private static function importedSiblingNamespaces(string $content): array
    {
        preg_match_all('/(?:^|\s)use\s+(?:function\s+|const\s+)?(Studeo\\\\(?!Identity\\\\)[A-Za-z0-9_]+)\\\\/m', $content, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}
