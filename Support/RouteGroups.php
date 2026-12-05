<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use LogicException;

final class RouteGroups
{
    public const array GROUPS = ['credentials', 'account', 'api.account', 'api.admin'];

    /** @var list<string> */
    private static array $ignored = [];

    private static bool $consulted = false;

    public function __construct(
        private Repository $config,
    ) {}

    /**
     * A group that is ignored stays off whatever the configuration says. Once a group has been asked
     * for, the routes are being registered and a later call could change nothing.
     */
    public static function ignore(string ...$groups): void
    {
        if ($groups === []) {
            throw new InvalidArgumentException('Name at least one route group to ignore.');
        }

        foreach ($groups as $group) {
            self::ensureKnown($group);
        }

        if (self::$consulted) {
            throw new LogicException('Identity has already registered its routes; call Identity::ignoreRoutes() in the register method of a provider.');
        }

        self::$ignored = array_values(array_unique([...self::$ignored, ...$groups]));
    }

    public static function flush(): void
    {
        self::$ignored = [];
        self::$consulted = false;
    }

    public function enabled(string $group): bool
    {
        self::$consulted = true;
        self::ensureKnown($group);
        $this->ensureNoUnknownGroupIsConfigured();

        $value = $this->config->get("identity.routes.{$group}");

        if (! is_bool($value)) {
            throw new InvalidArgumentException("Configuration key [identity.routes.{$group}] must be true or false.");
        }

        return $value && ! in_array($group, self::$ignored, true);
    }

    private static function ensureKnown(string $group): void
    {
        if (! in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException("Unknown route group [{$group}].");
        }
    }

    private function ensureNoUnknownGroupIsConfigured(): void
    {
        $unknown = array_diff($this->configuredGroups(), self::GROUPS);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown route group in [identity.routes]: '.implode(', ', $unknown).'.');
        }
    }

    /**
     * @return list<string>
     */
    private function configuredGroups(): array
    {
        $configured = $this->config->get('identity.routes');
        $names = [];

        foreach (is_array($configured) ? $configured : [] as $name => $value) {
            $names = [...$names, ...is_array($value) ? array_map(fn (string|int $inner): string => "{$name}.{$inner}", array_keys($value)) : [(string) $name]];
        }

        return $names;
    }
}
