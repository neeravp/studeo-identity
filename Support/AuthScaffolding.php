<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Composer\InstalledVersions;

/**
 * Finds sign-in code that another package or a starter kit has already put into the host, which
 * `identity:install` must not build on top of.
 */
final class AuthScaffolding
{
    /**
     * @param  list<string>  $packages  Composer packages that bring their own sign-in code
     * @param  string  $provider  the Fortify provider that Laravel's starter kits put into the application
     */
    public function __construct(
        private readonly array $packages = ['laravel/breeze', 'laravel/jetstream'],
        private readonly string $provider = 'App\\Providers\\FortifyServiceProvider',
    ) {}

    /**
     * @return list<string> a short description of each thing found, empty when the host is clean
     */
    public function found(): array
    {
        $found = [];

        foreach ($this->packages as $package) {
            if (InstalledVersions::isInstalled($package)) {
                $found[] = "the package {$package} is installed";
            }
        }

        if (class_exists($this->provider)) {
            $found[] = 'the application has its own '.$this->provider;
        }

        return $found;
    }
}
