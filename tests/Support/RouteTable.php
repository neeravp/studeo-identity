<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Routing\RouteCollection;
use RuntimeException;

final class RouteTable
{
    /**
     * Loads one route file into an empty route collection under the given configuration and
     * returns its routes as rows. The configuration and the routes of the application are put back.
     *
     * @param  array<string, mixed>  $config
     * @return list<array{name: string|null, methods: list<string>, uri: string}>
     */
    public static function of(string $routeFile, array $config): array
    {
        $originalConfig = [];

        foreach (array_keys($config) as $key) {
            $originalConfig[$key] = config($key);
        }

        $originalRoutes = app('router')->getRoutes();

        try {
            config()->set($config);
            app('router')->setRoutes(new RouteCollection);

            (static function (string $file): void {
                require $file;
            })($routeFile);

            $rows = [];

            foreach (app('router')->getRoutes()->getRoutes() as $route) {
                $methods = array_values(array_diff($route->methods(), ['HEAD']));
                sort($methods);
                $rows[] = ['name' => $route->getName(), 'methods' => $methods, 'uri' => $route->uri()];
            }

            return $rows;
        } finally {
            config()->set($originalConfig);
            $restoredRoutes = new RouteCollection;

            foreach ($originalRoutes->getRoutes() as $route) {
                $restoredRoutes->add($route);
            }

            $restoredRoutes->refreshNameLookups();
            app('router')->setRoutes($restoredRoutes);
        }
    }

    /**
     * @param  list<array{name: string|null, methods: list<string>, uri: string}>  $rows
     * @return array<string, array{name: string, methods: list<string>, uri: string}>
     */
    public static function byName(array $rows): array
    {
        $byName = [];

        foreach ($rows as $row) {
            $name = $row['name'];

            if ($name === null) {
                throw new RuntimeException("route [{$row['uri']}] has no name");
            }

            if (isset($byName[$name])) {
                throw new RuntimeException("route name [{$name}] is registered twice");
            }

            $byName[$name] = ['name' => $name, 'methods' => $row['methods'], 'uri' => $row['uri']];
        }

        return $byName;
    }
}
