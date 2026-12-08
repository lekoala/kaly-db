<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use PDO;
use RuntimeException;

use function getenv;
use function is_string;
use function preg_match;
use function preg_replace;
use function stripos;

final class PostgresServer
{
    public static function dsn(): string
    {
        $dsn = getenv('KALY_DB_TEST_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'pgsql:')) {
            throw new RuntimeException('KALY_DB_TEST_DSN must name an explicit disposable pgsql database');
        }

        return $dsn;
    }

    public static function configured(): bool
    {
        $dsn = getenv('KALY_DB_TEST_DSN');
        return is_string($dsn) && str_starts_with($dsn, 'pgsql:');
    }

    public static function assertDisposable(string $dsn): void
    {
        $database = self::databaseName($dsn);
        if ($database === '') {
            throw new RuntimeException('The PostgreSQL test DSN must contain dbname=');
        }
        if (stripos($database, 'test') === false && getenv('KALY_DB_TEST_ALLOW_DESTRUCTIVE') !== '1') {
            throw new RuntimeException('Refusing PostgreSQL schema tests against a database whose name does not contain "test"');
        }
    }

    public static function connect(string $dsn): PDO
    {
        return new PDO($dsn, getenv('KALY_DB_TEST_USER') ?: null, getenv('KALY_DB_TEST_PASSWORD') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function adminPdo(): PDO
    {
        $dsn = self::dsn();
        self::assertDisposable($dsn);

        return self::connect($dsn);
    }

    public static function databaseName(string $dsn): string
    {
        $matches = [];
        return preg_match('/(?:^|[;:])dbname=([^;]+)/', $dsn, $matches) === 1 ? $matches[1] : '';
    }

    public static function dsnWithDatabase(string $dsn, string $database): string
    {
        $replaced = preg_replace('/((?:^|[;:])dbname=)[^;]+/', '$1' . $database, $dsn, 1);
        if (!is_string($replaced) || $replaced === $dsn) {
            throw new RuntimeException('Cannot change dbname in the PostgreSQL test DSN');
        }

        return $replaced;
    }
}
