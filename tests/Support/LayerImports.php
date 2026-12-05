<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

final class LayerImports
{
    /**
     * @var array<string, list<string>>
     */
    public const array TABLE = [
        'Support' => ['Support'],
        'Exceptions' => ['Support', 'Exceptions'],
        'Events' => ['Support', 'Events'],
        'Rules' => ['Support', 'Rules'],
        'Contracts' => ['Contracts', 'Data', 'Support'],
        'Data' => ['Contracts', 'Data', 'Support'],
        'Services' => ['Models', 'Data', 'Contracts', 'Exceptions', 'Support', 'Services'],
        'Jobs' => ['Contracts', 'Support', 'Jobs'],
        'Models' => ['Events', 'Exceptions', 'Contracts', 'Support', 'Models', 'Database/Factories'],
        'Models/Concerns' => ['Models', 'Exceptions', 'Events', 'Contracts', 'Support', 'Models/Concerns'],
        'Notifications' => ['Events', 'Contracts', 'Support', 'Notifications'],
        'Actions' => ['Models', 'Data', 'Events', 'Contracts', 'Exceptions', 'Notifications', 'Rules', 'Jobs', 'Support', 'Actions'],
        'Policies' => ['Models', 'Contracts', 'Support', 'Policies'],
        'Listeners' => ['Events', 'Actions', 'Models', 'Notifications', 'Support', 'Listeners'],
        'Http/Requests' => ['Rules', 'Data', 'Support', 'Http/Requests'],
        'Http/Middleware' => ['Actions', 'Models', 'Support', 'Http/Middleware'],
        'Http/Controllers' => ['Actions', 'Contracts', 'Data', 'Exceptions', 'Models', 'Http/Requests', 'Support', 'Http/Controllers'],
        'Fortify' => ['Actions', 'Contracts', 'Data', 'Exceptions', 'Models', 'Support', 'Fortify'],
        'Console' => ['Actions', 'Data', 'Exceptions', 'Models', 'Support', 'Console'],
        'Database/Factories' => ['Models', 'Support', 'Database/Factories'],
        'Database/Seeders' => ['Actions', 'Data', 'Models', 'Support', 'Database/Seeders'],
        'routes' => ['Support', 'Http/Controllers'],
    ];

    // Mutual pairs: Contracts with Data for DTO contracts, Models with Database/Factories for model factories
    /**
     * @var list<array{string, string}>
     */
    public const array ALLOWED_MUTUAL_PAIRS = [
        ['Contracts', 'Data'],
        ['Models', 'Database/Factories'],
    ];

    private const string PROVIDER_FILE = 'IdentityServiceProvider.php';

    private const string HTTP_NAMESPACE = 'Studeo\\Identity\\Http\\';

    /**
     * @param  array<string, string>  $files
     * @return list<string>
     */
    public static function check(array $files): array
    {
        $violations = [];

        foreach ($files as $path => $content) {
            foreach (self::checkFile($path, $content) as $violation) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    /**
     * Finds every reference to the Http layer outside the files that may hold one:
     * the routes file may name controllers, the provider may name middleware, and
     * the Http folder may name itself. The text is read as it is (use lines, inline
     * names, names in strings, group imports, comments); tests are not checked.
     *
     * @param  array<string, string>  $files
     * @return list<string>
     */
    public static function httpReferences(array $files): array
    {
        $violations = [];

        foreach ($files as $path => $content) {
            $normalized = ltrim(str_replace('\\', '/', $path), './');

            if (str_starts_with($normalized, 'Http/') || str_starts_with($normalized, 'tests/')) {
                continue;
            }

            $allowed = match (true) {
                $normalized === self::PROVIDER_FILE => self::HTTP_NAMESPACE.'Middleware\\',
                str_starts_with($normalized, 'routes/') => self::HTTP_NAMESPACE.'Controllers\\',
                default => null,
            };

            preg_match_all('/Studeo\\\\{1,2}Identity\\\\{1,2}Http(?:\\\\{1,2}[A-Za-z0-9_]+)*/', $content, $matches);

            foreach ($matches[0] as $match) {
                $reference = str_replace('\\\\', '\\', $match);

                if ($allowed === null || ! str_starts_with($reference, $allowed)) {
                    $violations[] = "File {$path} references [{$reference}] outside the places that may name the Http layer";
                }
            }

            if (preg_match('/Studeo\\\\Identity\\\\\{[^}]*\bHttp\b/s', $content) === 1) {
                $violations[] = "File {$path} imports the Http layer in a group import";
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    public static function checkFile(string $path, string $content): array
    {
        if (! self::isLayered($path)) {
            return [];
        }

        $layer = self::layerForPath($path);
        if ($layer === null) {
            $top = explode('/', ltrim(str_replace('\\', '/', $path), './'))[0];

            return ["Folder [{$top}] in {$path} is not an allowed architectural layer in the charter"];
        }

        return self::checkImports($path, $layer, $content);
    }

    public static function isLayered(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        $normalized = ltrim($normalized, './');

        if (str_starts_with($normalized, 'tests/') || str_starts_with($normalized, 'config/')) {
            return false;
        }

        if (str_starts_with(strtolower($normalized), 'database/migrations/')) {
            return false;
        }

        return str_contains($normalized, '/');
    }

    public static function layerForPath(string $path): ?string
    {
        $normalized = str_replace('\\', '/', $path);
        $normalized = ltrim($normalized, './');

        if (str_starts_with($normalized, 'Models/Concerns/')) {
            return 'Models/Concerns';
        }

        if (str_starts_with($normalized, 'Models/')) {
            return 'Models';
        }

        if (str_starts_with(strtolower($normalized), 'database/factories/')) {
            return 'Database/Factories';
        }

        if (str_starts_with(strtolower($normalized), 'database/seeders/')) {
            return 'Database/Seeders';
        }

        if (str_starts_with($normalized, 'Http/Requests/')) {
            return 'Http/Requests';
        }

        if (str_starts_with($normalized, 'Http/Middleware/')) {
            return 'Http/Middleware';
        }

        if (str_starts_with($normalized, 'Http/Controllers/')) {
            return 'Http/Controllers';
        }

        if (str_starts_with($normalized, 'routes/')) {
            return 'routes';
        }

        $top = explode('/', $normalized)[0];

        return isset(self::TABLE[$top]) ? $top : null;
    }

    public static function layerForImport(string $importedFqcn): ?string
    {
        $sub = ltrim($importedFqcn, '\\');
        if (! str_starts_with($sub, 'Studeo\\Identity\\')) {
            return null;
        }

        $relative = substr($sub, strlen('Studeo\\Identity\\'));
        $relative = str_replace('\\', '/', $relative);

        if (str_starts_with($relative, 'Models/Concerns/')) {
            return 'Models/Concerns';
        }

        if (str_starts_with($relative, 'Models/')) {
            return 'Models';
        }

        if (str_starts_with(strtolower($relative), 'database/factories/')) {
            return 'Database/Factories';
        }

        if (str_starts_with(strtolower($relative), 'database/seeders/')) {
            return 'Database/Seeders';
        }

        if (str_starts_with($relative, 'Http/Requests/')) {
            return 'Http/Requests';
        }

        if (str_starts_with($relative, 'Http/Middleware/')) {
            return 'Http/Middleware';
        }

        if (str_starts_with($relative, 'Http/Controllers/')) {
            return 'Http/Controllers';
        }

        return explode('/', $relative)[0];
    }

    /**
     * @return list<string>
     */
    public static function detectCycles(): array
    {
        $cycles = [];
        $visited = [];
        $stack = [];

        foreach (array_keys(self::TABLE) as $node) {
            self::dfsCycles($node, $visited, $stack, $cycles);
        }

        return $cycles;
    }

    /**
     * @return list<string>
     */
    private static function checkImports(string $path, string $layer, string $content): array
    {
        $violations = [];
        preg_match_all('/^use\s+(?:function\s+|const\s+)?\\\\?(Studeo\\\\Identity\\\\[a-zA-Z0-9_\\\\]+)/m', $content, $matches);

        foreach ($matches[1] as $importedFqcn) {
            $importedLayer = self::layerForImport($importedFqcn);
            if ($importedLayer === null) {
                continue;
            }

            if (! isset(self::TABLE[$importedLayer])) {
                $violations[] = "File {$path} in layer [{$layer}] imports unlisted layer [{$importedLayer}]";

                continue;
            }

            if (! in_array($importedLayer, self::TABLE[$layer], true)) {
                $violations[] = "File {$path} in layer [{$layer}] illegally imports [{$importedLayer}]";
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, bool>  $visited
     * @param  list<string>  $stack
     * @param  list<string>  $cycles
     */
    private static function dfsCycles(string $node, array &$visited, array &$stack, array &$cycles): void
    {
        $stackIndex = array_search($node, $stack, true);
        if ($stackIndex !== false) {
            $cycle = array_slice($stack, $stackIndex);
            $cycle[] = $node;
            if (! self::isAllowedCycle($cycle)) {
                $cycleStr = implode(' -> ', $cycle);
                if (! in_array($cycleStr, $cycles, true)) {
                    $cycles[] = $cycleStr;
                }
            }

            return;
        }

        if (isset($visited[$node])) {
            return;
        }

        $visited[$node] = true;
        $stack[] = $node;

        foreach (self::TABLE[$node] ?? [] as $neighbor) {
            if ($neighbor === $node) {
                continue;
            }

            self::dfsCycles($neighbor, $visited, $stack, $cycles);
        }

        array_pop($stack);
    }

    /**
     * @param  list<string>  $cycle
     */
    private static function isAllowedCycle(array $cycle): bool
    {
        $count = count($cycle);
        for ($i = 0; $i < $count - 1; $i++) {
            if (! self::isAllowedMutualPair($cycle[$i], $cycle[$i + 1])) {
                return false;
            }
        }

        return true;
    }

    private static function isAllowedMutualPair(string $a, string $b): bool
    {
        foreach (self::ALLOWED_MUTUAL_PAIRS as [$first, $second]) {
            if (($a === $first && $b === $second) || ($a === $second && $b === $first)) {
                return true;
            }
        }

        return false;
    }
}
