<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Studeo\Identity\Tests\Support\TestDatabase;
use Studeo\Identity\Tests\TestCase;

it('accepts 127.0.0.1 with identity_test and loopback hosts', function (string $host, string $database) {
    expect(fn () => TestDatabase::assertSafe($host, $database))->not->toThrow(Throwable::class);
})->with([
    'ipv4 loopback' => ['127.0.0.1', 'identity_test'],
    'localhost' => ['localhost', 'identity_test'],
    'ipv6 loopback' => ['::1', 'identity_test'],
]);

it('throws runtime exception for a remote host', function () {
    expect(fn () => TestDatabase::assertSafe('192.168.1.50', 'identity_test'))
        ->toThrow(RuntimeException::class);
});

it('throws runtime exception for a database name that does not end in _test', function () {
    expect(fn () => TestDatabase::assertSafe('127.0.0.1', 'identity_production'))
        ->toThrow(RuntimeException::class);
});

it('refuses environment definition in test case when database name does not end in _test', function () {
    $app = app();
    putenv('DB_DATABASE=identity_production');

    try {
        $testCase = new class('guard') extends TestCase
        {
            public function callDefineEnvironment(Application $app): void
            {
                $this->defineEnvironment($app);
            }
        };

        expect(fn () => $testCase->callDefineEnvironment($app))
            ->toThrow(RuntimeException::class, 'test database name must end in _test');
    } finally {
        putenv('DB_DATABASE=identity_test');
    }
});

it('reads the driver of the suite from the configuration and refuses one that is not supported', function () {
    $original = getenv('DB_CONNECTION');

    try {
        putenv('DB_CONNECTION=mysql');
        expect(TestDatabase::driver())->toBe('mysql')
            ->and(TestDatabase::connection()['driver'])->toBe('mysql');

        putenv('DB_CONNECTION=pgsql');
        expect(TestDatabase::driver())->toBe('pgsql')
            ->and(TestDatabase::connection()['driver'])->toBe('pgsql');

        putenv('DB_CONNECTION=sqlite');
        expect(fn () => TestDatabase::driver())->toThrow(RuntimeException::class, 'Unsupported test database driver');
    } finally {
        putenv($original === false ? 'DB_CONNECTION' : "DB_CONNECTION={$original}");
    }
});
