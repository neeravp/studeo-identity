<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Composer\InstalledVersions;

/**
 * The Composer constraint with which a frontend is required: it must match the installed Identity.
 */
final class FrontendConstraint
{
    private const PACKAGE = 'studeo/identity';

    public function __construct(
        private readonly ?string $installedVersion = null,
    ) {}

    public function forInstalledIdentity(): string
    {
        $version = $this->installedVersion ?? InstalledVersions::getPrettyVersion(self::PACKAGE);

        return $this->forVersion((string) $version);
    }

    /**
     * A development version (a branch, a path repository) is required as `@dev`; a tagged version
     * as the caret form of its major and minor, which under 0.x also pins the minor.
     */
    public function forVersion(string $version): string
    {
        if (preg_match('/^v?(\d+)\.(\d+)\.\d+$/', $version, $parts) !== 1) {
            return '@dev';
        }

        return "^{$parts[1]}.{$parts[2]}";
    }
}
