<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use RuntimeException;

final class TestDatabase
{
    private const array ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    public static function assertSafe(string $host, string $database): void
    {
        if (! self::isAllowedHost($host)) {
            throw new RuntimeException("Unsafe database host [{$host}]: tests may only run against localhost");
        }

        if (! self::isTestDatabase($database)) {
            throw new RuntimeException("Unsafe database name [{$database}]: test database name must end in _test");
        }
    }

    /**
     * The driver the suite runs on, from the configuration: pgsql (the default) or mysql.
     */
    public static function driver(): string
    {
        $driver = (string) (getenv('DB_CONNECTION') ?: 'pgsql');

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException("Unsupported test database driver [{$driver}]: use pgsql or mysql");
        }

        return $driver;
    }

    /**
     * @return array<string, mixed>
     */
    public static function connection(): array
    {
        $driver = self::driver();
        $host = (string) (getenv('DB_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('DB_PORT') ?: ($driver === 'mysql' ? 3306 : 5432));
        $database = (string) (getenv('DB_DATABASE') ?: 'identity_test');
        $username = (string) (getenv('DB_USERNAME') ?: ($driver === 'mysql' ? 'root' : 'postgres'));
        $password = getenv('DB_PASSWORD') !== false ? (string) getenv('DB_PASSWORD') : ($driver === 'mysql' ? '' : 'postgres');

        if ($driver === 'mysql') {
            return [
                'driver' => 'mysql',
                'host' => $host,
                'port' => $port,
                'database' => $database,
                'username' => $username,
                'password' => $password,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_0900_ai_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => null,
            ];
        }

        return [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];
    }

    private static function isAllowedHost(string $host): bool
    {
        return in_array($host, self::ALLOWED_HOSTS, true);
    }

    private static function isTestDatabase(string $database): bool
    {
        return str_ends_with($database, '_test');
    }
}
