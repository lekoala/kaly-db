<?php

declare(strict_types=1);

namespace Kaly\Db\Tests;

use Kaly\Db\Database;
use Kaly\Db\DateTimeEncoder;
use Kaly\Db\Table;
use PDO;
use RuntimeException;

final readonly class DatabaseFixture
{
    /**
     * @param Table<array<string,mixed>> $table
     */
    private function __construct(
        public Database $db,
        public Table $table,
        public string $tableName,
        public string $driver,
    ) {}

    public static function connect(): self
    {
        $driver = self::driverFromDsn();
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException("Missing required PDO driver $driver");
        }

        $db = Database::connect(
            self::dsn(),
            getenv('KALY_DB_TEST_USER') ?: null,
            getenv('KALY_DB_TEST_PASSWORD') ?: null,
            options: $driver === 'sqlite' ? [] : [PDO::ATTR_EMULATE_PREPARES => false],
            encoders: [new DateTimeEncoder()],
        );
        // The temporary table and its data belong to this test's connection.
        $tableName = 'kaly_db_test_' . bin2hex(random_bytes(6));
        $db->execute(
            "CREATE TEMPORARY TABLE $tableName (id INTEGER PRIMARY KEY, title VARCHAR(200) NOT NULL, active BOOLEAN NOT NULL, views INTEGER NOT NULL, published_at VARCHAR(40) NULL)",
        );
        $table = $db->table($tableName);
        $table->insertMany([
            ['id' => 1, 'title' => 'first', 'active' => true, 'views' => 0],
            ['id' => 2, 'title' => "O'Reilly", 'active' => false, 'views' => 0],
        ]);

        return new self($db, $table, $tableName, $driver);
    }

    public static function driverFromDsn(): string
    {
        return explode(':', self::dsn(), 2)[0];
    }

    private static function dsn(): string
    {
        return getenv('KALY_DB_TEST_DSN') ?: 'sqlite::memory:';
    }
}
