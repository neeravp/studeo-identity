<?php

declare(strict_types=1);

use Studeo\Identity\Tests\Support\TestDatabase;

require_once __DIR__.'/../vendor/autoload.php';

$connection = TestDatabase::connection();
$host = $connection['host'];
$port = $connection['port'];
$database = $connection['database'];
$username = $connection['username'];
$password = $connection['password'];

TestDatabase::assertSafe($host, $database);

$driver = TestDatabase::driver();
$dsn = $driver === 'mysql'
    ? "mysql:host={$host};port={$port}"
    : "pgsql:host={$host};port={$port};dbname=postgres";

try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (PDOException $e) {
    throw new RuntimeException("The {$driver} server must be running on configured host {$host} and port {$port} to run tests: {$e->getMessage()}", 0, $e);
}

if ($driver === 'mysql') {
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");

    return;
}

$statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :dbname');
$statement->execute([':dbname' => $database]);

if (! $statement->fetchColumn()) {
    $pdo->exec("CREATE DATABASE \"{$database}\"");
}
