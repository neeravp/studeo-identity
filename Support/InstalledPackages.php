<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Composer\InstalledVersions;

final class InstalledPackages
{
    /**
     * @param  list<string>|null  $only  when given, only these packages count as installed (for a test of a caller)
     */
    public function __construct(
        private readonly ?array $only = null,
    ) {}

    public function has(string $package): bool
    {
        if ($this->only !== null) {
            return in_array($package, $this->only, true);
        }

        return InstalledVersions::isInstalled($package);
    }
}
