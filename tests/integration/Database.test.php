<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Parameter;
use Kaly\Db\Row;
use Kaly\Db\Sql;
use Kaly\Db\Table;
use Kaly\Db\Tests\DatabaseFixture;
use Kaly\Db\TransactionManager;

use function Kaly\Tests\expect;
use function Kaly\Tests\skip;
use function Kaly\Tests\skipIf;
use function Kaly\Tests\test;

enum IntegrationStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

final readonly class IntegrationPostRow
{
    public function __construct(
        public int $id,
        public string $title,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row);
        return new self($r->int('id'), $r->string('title'));
    }
}

final readonly class IntegrationTables
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return Table<IntegrationPostRow> */
    public function posts(): Table
    {
        return $this->db->table('kaly_db_catalog_posts', map: IntegrationPostRow::fromRow(...));
    }
}

$tests = [
    test('CRUD, NULL, bool, limit, expression, clock', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        expect($table->count())->toBe(2);
        expect($table->count(['active' => true]))->toBe(1);
        expect($table->count(['published_at' => null]))->toBe(2);
        $fragment = Sql::and(
            Sql::expr('active = ?', [true]),
            Sql::or(Sql::expr('title LIKE ?', ['first%']), Sql::expr('title = ?', ["O'Reilly"])),
            Sql::expr('views BETWEEN ? AND ?', [0, 0]),
        );
        expect($table->count($fragment))->toBe(1);
        expect($table->exists($fragment))->toBe(true);
        expect($table->fetchOneBy($fragment)['title'] ?? null)->toBe('first');
        expect($table->count(Sql::expr('published_at IS NULL')))->toBe(2);
        expect($table->count(Sql::expr('active = ? -- active rows', [true])))->toBe(1);
        $injection = Sql::and(Sql::expr('views >= ?', [0]), Sql::expr('title = ?', ["first' OR '1'='1"]));
        expect($table->count($injection))->toBe(0);
        $allViews = Sql::expr('views >= ?', [0]);
        expect($table->count($allViews))->toBe(2);
        expect($table->fetchBy($allViews, orderBy: ['id' => 'DESC'], limit: 1, offset: 1)[0]['title'] ?? null)->toBe('first');
        expect($table->fetchOneBy(['id' => 2])['title'] ?? null)->toBe("O'Reilly");
        expect($table->fetchBy(orderBy: ['id' => 'DESC'], limit: 1, offset: 1)[0]['title'])->toBe('first');
        expect($table->exists(['id' => 1]))->toBe(true);
        expect($table->exists(['id' => 3]))->toBe(false);
        $time = new DateTimeImmutable('2026-01-02T03:04:05Z');
        expect($table->update(['views' => Sql::expr('views + ?', [2]), 'published_at' => $time], ['id' => 1, 'published_at' => null]))
            ->toBe(1);
        expect($table->update(['published_at' => $time], ['id' => 1, 'published_at' => null]))->toBe(0);
        expect($table->fetchOneBy(['id' => 1])['published_at'] ?? null)->toBe('2026-01-02 03:04:05.000000+00:00');
        expect((int) ($table->fetchOneBy(['id' => 1])['views'] ?? null))->toBe(2);
        expect($table->delete(['id' => 1]))->toBe(1);
        expect($table->fetchOneBy(['id' => 1]))->toBe(null);
    }),
    test('table-level mapper maps multiple and single rows only on row reads', static function (DatabaseFixture $fixture): void {
        $mappedCalls = 0;
        /** @var callable(array<string,mixed>):IntegrationPostRow $mapper */
        $mapper = static function (array $row) use (&$mappedCalls): IntegrationPostRow {
            ++$mappedCalls;
            /** @var array<string,mixed> $row */
            return IntegrationPostRow::fromRow($row);
        };
        $table = $fixture->db->table($fixture->tableName, map: $mapper);

        $rows = $table->fetchAll(orderBy: ['id' => 'ASC']);
        expect(count($rows))->toBe(2);
        expect($rows[0] instanceof IntegrationPostRow)->toBe(true);
        expect($rows[0]->id)->toBe(1);
        expect($rows[1]->title)->toBe("O'Reilly");

        $one = $table->fetchOneBy(['id' => 1]);
        expect($one instanceof IntegrationPostRow)->toBe(true);
        expect($one?->title)->toBe('first');
        expect($table->fetchOneBy(['id' => 999]))->toBe(null);
        expect($table->fetchBy(['id' => 999]))->toBe([]);
        expect($mappedCalls)->toBe(3);

        $beforeWrites = $mappedCalls;
        expect($table->count())->toBe(2);
        expect($table->exists())->toBe(true);
        expect($table->insert(['id' => 3, 'title' => 'write', 'active' => true, 'views' => 0]))->toBe(1);
        expect($table->update(['title' => 'written'], ['id' => 3]))->toBe(1);
        expect($table->delete(['id' => 3]))->toBe(1);
        expect($mappedCalls)->toBe($beforeWrites);
    }),
    test('a prebuilt typed catalog participates in commit and rollback', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $db->execute('CREATE TEMPORARY TABLE kaly_db_catalog_posts (id INTEGER PRIMARY KEY, title VARCHAR(200) NOT NULL)');
        $tables = new IntegrationTables($db);
        $tables->posts()->insert(['id' => 1, 'title' => 'before transaction']);

        $db->transactional(static function () use ($tables): void {
            $tables->posts()->insert(['id' => 2, 'title' => 'committed']);
        });
        expect($tables->posts()->fetchOneBy(['id' => 2])?->title)->toBe('committed');

        expect(static fn() => $db->transactional(static function () use ($tables): never {
            $tables->posts()->insert(['id' => 3, 'title' => 'rolled back']);
            expect($tables->posts()->fetchOneBy(['id' => 3])?->title)->toBe('rolled back');
            throw new DomainException('rollback catalog write');
        }))
            ->toThrow(DomainException::class);
        expect($tables->posts()->fetchOneBy(['id' => 3]))->toBe(null);
        expect($tables->posts()->fetchOneBy(['id' => 1])?->title)->toBe('before transaction');
    }),
    test('backed enums bind in table criteria', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $tableName = 'kaly_db_enum_' . bin2hex(random_bytes(6));
        $db->execute("CREATE TEMPORARY TABLE $tableName (id INTEGER PRIMARY KEY, status VARCHAR(20) NOT NULL, label VARCHAR(20) NOT NULL)");
        $table = $db->table($tableName);
        $table->insertMany([
            ['id' => 1, 'status' => IntegrationStatus::Draft, 'label' => 'draft'],
            ['id' => 2, 'status' => IntegrationStatus::Published, 'label' => 'published'],
        ]);
        $rows = $table->fetchBy(['status' => IntegrationStatus::Published]);
        expect(count($rows))->toBe(1);
        expect($rows[0]['label'] ?? null)->toBe('published');
    }),
    test('Row decodes scalar JSON decimal enum and datetime representations returned by the driver', static function (
        DatabaseFixture $fixture,
    ): void {
        $db = $fixture->db;
        $tableName = 'kaly_db_row_' . bin2hex(random_bytes(6));
        $jsonType = match ($fixture->driver) {
            'pgsql' => 'JSONB',
            'mysql' => 'JSON',
            default => 'TEXT',
        };
        $decimalType = match ($fixture->driver) {
            'pgsql', 'mysql' => 'DECIMAL(10,2)',
            default => 'TEXT',
        };
        $floatType = match ($fixture->driver) {
            'pgsql' => 'DOUBLE PRECISION',
            'mysql' => 'DOUBLE',
            default => 'REAL',
        };
        $db->execute(
            "CREATE TEMPORARY TABLE $tableName (id INTEGER PRIMARY KEY, active BOOLEAN NOT NULL, status VARCHAR(20) NOT NULL, "
            . "payload $jsonType NOT NULL, rating $decimalType NOT NULL, ratio $floatType NOT NULL, updated_at VARCHAR(40) NOT NULL)",
        );
        $db->execute("INSERT INTO $tableName (id, active, status, payload, rating, ratio, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)", [
            1,
            true,
            IntegrationStatus::Published,
            '{"featured":true}',
            '9.50',
            1.25,
            '2026-01-02 03:04:05.123456+00:00',
        ]);

        $native = $db->fetchOne("SELECT active, status, payload, rating, ratio, updated_at FROM $tableName WHERE id = 1");
        if ($native === null) {
            throw new RuntimeException('Missing row representation fixture');
        }
        $row = new Row($native);
        expect($row->bool('active'))->toBe(true);
        expect($row->enum('status', IntegrationStatus::class))->toBe(IntegrationStatus::Published);
        expect($row->jsonMap('payload'))->toBe(['featured' => true]);
        expect($row->decimal('rating'))->toBe('9.50');
        expect($row->float('ratio'))->toBe(1.25);
        expect($row->dateTime('updated_at')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.123456+00:00');
    }),
    test('Row decodes PostgreSQL timestamptz output as an explicit instant', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql') {
            skip('PostgreSQL timestamptz representation');
        }
        $db = $fixture->db;
        $tableName = 'kaly_db_row_ts_' . bin2hex(random_bytes(6));
        $db->execute("SET TIME ZONE 'UTC'");
        $db->execute("CREATE TEMPORARY TABLE $tableName (event_at TIMESTAMPTZ(6) NOT NULL)");
        $db->execute("INSERT INTO $tableName (event_at) VALUES (?)", ['2026-01-02 03:04:05.123456+05:30']);

        $native = $db->fetchOne("SELECT event_at FROM $tableName");
        if ($native === null) {
            throw new RuntimeException('Missing timestamptz fixture');
        }
        $instant = new Row($native)->dateTime('event_at');
        expect($instant->format('u'))->toBe('123456');
        expect($instant->getTimestamp())->toBe(new DateTimeImmutable('2026-01-02 03:04:05.123456+05:30')->getTimestamp());
    }),
    test('Row rejects native naive datetime output instead of inventing a timezone', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver === 'sqlite') {
            skip('SQLite has no native datetime type');
        }
        $db = $fixture->db;
        $tableName = 'kaly_db_row_naive_' . bin2hex(random_bytes(6));
        $type = $fixture->driver === 'pgsql' ? 'TIMESTAMP(6)' : 'DATETIME(6)';
        $db->execute("CREATE TEMPORARY TABLE $tableName (event_at $type NOT NULL)");
        $db->execute("INSERT INTO $tableName (event_at) VALUES (?)", ['2026-01-02 03:04:05.123456']);

        $native = $db->fetchOne("SELECT event_at FROM $tableName");
        if ($native === null) {
            throw new RuntimeException('Missing naive datetime fixture');
        }
        expect(static fn() => new Row($native)->dateTime('event_at'))->toThrow(UnexpectedValueException::class);
    }),
    test('table mapper exceptions propagate from row reads', static function (DatabaseFixture $fixture): void {
        $failure = new DomainException('invalid row');
        $table = $fixture->db->table($fixture->tableName, map: static function (array $row) use ($failure): never {
            throw $failure;
        });
        expect($table->fetchBy(...))->toThrow(DomainException::class);
        expect(static fn() => $table->fetchOneBy(['id' => 1]))->toThrow(DomainException::class);
    }),
    test('truncate empties the table explicitly', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        expect($table->count())->toBe(2);
        $table->truncate();
        expect($table->count())->toBe(0);
        expect($table->insert(['id' => 10, 'title' => 'after truncate', 'active' => true, 'views' => 0]))->toBe(1);
        expect($table->fetchOneBy(['id' => 10])['title'] ?? null)->toBe('after truncate');
    }),
    test('mysql truncate is refused inside a transaction', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'mysql') {
            skip('MySQL-specific implicit commit guard');
        }
        $table = $fixture->table;
        $fixture->db->transactional(static function () use ($table): void {
            expect($table->truncate(...))->toThrow(LogicException::class);
        });
        expect($table->count())->toBe(2);
    }),
    test('native fetch, mapping and pairs', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $tableName = $fixture->tableName;
        expect($db->fetchValue("SELECT title FROM $tableName WHERE id = :id", ['id' => 1]))->toBe('first');
        expect($db->fetchValue("SELECT published_at FROM $tableName WHERE id = ?", [1]))->toBe(null);
        expect(static fn() => $db->fetchValue("SELECT id FROM $tableName WHERE id = 999"))->toThrow(UnderflowException::class);
        expect($db->fetchColumn("SELECT title FROM $tableName ORDER BY id"))->toBe(['first', "O'Reilly"]);
        expect($db->fetchPairs("SELECT id, title FROM $tableName ORDER BY id"))->toBe([1 => 'first', 2 => "O'Reilly"]);
        expect($db->fetchAll("SELECT title FROM $tableName ORDER BY id", map: static fn(array $r): string => (string) $r['title']))->toBe([
            'first',
            "O'Reilly",
        ]);
        expect(iterator_to_array($db->iterate(
            "SELECT title FROM $tableName ORDER BY id",
            map: static fn(array $r): string => (string) $r['title'],
        )))->toBe(['first', "O'Reilly"]);
        expect(static fn() => $db->fetchPairs("SELECT 1, title FROM $tableName"))->toThrow(UnexpectedValueException::class);
    }),
    test('JSON parameter round-trips as text', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        $payload = ['name' => "O'Reilly", 'ratio' => 0.0];
        expect($table->update(['title' => Parameter::json($payload)], ['id' => 1]))->toBe(1);
        expect($table->fetchOneBy(['id' => 1])['title'] ?? null)->toBe('{"name":"O\'Reilly","ratio":0.0}');
    }),
    test('transaction rollback, commit, nested refusal', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $table = $fixture->table;
        expect(static fn() => $db->transactional(static function (Database $tx) use ($table): never {
            $table->delete(['id' => 1]);
            throw new DomainException('rollback');
        }))
            ->toThrow(DomainException::class);
        expect($table->count())->toBe(2);
        expect($db->transactional(static function (Database $tx) use ($table): int {
            expect(static fn() => $tx->transactional(static fn() => null))->toThrow(LogicException::class);
            return $table->delete(['id' => 1]);
        }))
            ->toBe(1);
        expect($table->count())->toBe(1);
        expect(static fn() => $db->transactional(static function () use ($table): void {
            $table->insert(['id' => 3, 'title' => 'new', 'active' => true, 'views' => 0]);
            $table->insert(['id' => 3, 'title' => 'duplicate', 'active' => true, 'views' => 0]);
        }))
            ->toThrow(PDOException::class);
        expect($table->count())->toBe(1);
    }),
    test('transaction manager composes nested successes and failures', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        $manager = new TransactionManager($fixture->db);

        $manager->transactional(static function () use ($table, $manager): void {
            $table->insert(['id' => 3, 'title' => 'outer', 'active' => true, 'views' => 0]);
            try {
                $manager->transactional(static function () use ($table): void {
                    $table->delete(['id' => 1]);
                    throw new DomainException('nested failure');
                });
            } catch (DomainException) {
                // The nested scope is rolled back; the outer scope continues.
            }
            $table->insert(['id' => 4, 'title' => 'after nested failure', 'active' => true, 'views' => 0]);
        });

        expect($table->count())->toBe(4);
        expect($table->exists(['id' => 1]))->toBe(true);
        expect($table->exists(['id' => 3]))->toBe(true);
        expect($table->exists(['id' => 4]))->toBe(true);
    }),
    test('transaction manager outer rollback discards nested committed scopes', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        $manager = new TransactionManager($fixture->db);

        $manager->begin();
        $table->insert(['id' => 3, 'title' => 'outer', 'active' => true, 'views' => 0]);
        $manager->transactional(static function () use ($table): void {
            $table->insert(['id' => 4, 'title' => 'nested', 'active' => true, 'views' => 0]);
        });
        expect($table->count())->toBe(4);
        $manager->rollBack();

        expect($table->count())->toBe(2);
        expect($manager->depth())->toBe(0);
    }),
    test('postgresql recovers a SQL error by rolling back a nested savepoint', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql') {
            skip('PostgreSQL aborted-transaction recovery contract');
        }
        $db = $fixture->db;
        $manager = new TransactionManager($db);
        $manager->begin();

        expect(static fn() => $manager->transactional(static function () use ($db): void {
            $db->execute('SELECT definitely_missing_column');
        }))
            ->toThrow(PDOException::class);

        expect((int) $db->fetchValue('SELECT 1'))->toBe(1);
        expect($manager->depth())->toBe(1);
        $manager->rollBack();
    }),
    test('transaction manager recovers a deferred constraint commit failure', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver === 'mysql') {
            skip('MySQL does not support deferred constraint validation');
        }
        $db = $fixture->db;
        $suffix = bin2hex(random_bytes(6));
        $parent = 'kaly_tx_parent_' . $suffix;
        $child = 'kaly_tx_child_' . $suffix;
        if ($fixture->driver === 'sqlite') {
            $db->execute('PRAGMA foreign_keys = ON');
        }
        $db->execute("CREATE TEMPORARY TABLE $parent (id INTEGER PRIMARY KEY)");
        $db->execute(
            "CREATE TEMPORARY TABLE $child (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, "
            . "FOREIGN KEY (parent_id) REFERENCES $parent(id) DEFERRABLE INITIALLY DEFERRED)",
        );

        $manager = new TransactionManager($db);
        expect(static fn() => $manager->transactional(static function () use ($db, $child): void {
            $db->execute("INSERT INTO $child (id, parent_id) VALUES (1, 999)");
        }))
            ->toThrow(PDOException::class);

        expect((int) $db->fetchValue("SELECT COUNT(*) FROM $child"))->toBe(0);
        expect($manager->depth())->toBe(0);
        expect($db->pdo()->inTransaction())->toBe(false);
        $manager->begin();
        $manager->rollBack();
    }),
    test('transaction manager quotes a keyword-shaped manual savepoint', static function (DatabaseFixture $fixture): void {
        $manager = new TransactionManager($fixture->db);
        $manager->begin();
        $manager->createSavepoint('order');
        $fixture->table->insert(['id' => 3, 'title' => 'savepoint rollback', 'active' => true, 'views' => 0]);
        $manager->rollbackToSavepoint('order');
        $manager->releaseSavepoint('order');
        expect($fixture->table->exists(['id' => 3]))->toBe(false);
        $manager->rollBack();
    }),
    test('transaction manager rolls back an outer callback that leaves a manual savepoint open', static function (
        DatabaseFixture $fixture,
    ): void {
        $manager = new TransactionManager($fixture->db);
        expect(static fn() => $manager->transactional(static function () use ($fixture, $manager): void {
            $fixture->table->insert(['id' => 3, 'title' => 'invalid outer write', 'active' => true, 'views' => 0]);
            $manager->createSavepoint('manual_case');
        }))
            ->toThrow(LogicException::class);
        expect($fixture->table->exists(['id' => 3]))->toBe(false);
        expect($manager->depth())->toBe(0);
        expect($fixture->db->pdo()->inTransaction())->toBe(false);
    }),
    test('transaction manager generated savepoints avoid active manual names', static function (DatabaseFixture $fixture): void {
        $manager = new TransactionManager($fixture->db);
        $manager->begin();
        $manager->createSavepoint('kaly_sp_1');
        $manager->transactional(static function () use ($fixture): void {
            $fixture->table->insert(['id' => 3, 'title' => 'generated after manual', 'active' => true, 'views' => 0]);
        });
        expect($fixture->table->exists(['id' => 3]))->toBe(true);
        $manager->releaseSavepoint('kaly_sp_1');
        $manager->rollBack();
        expect($fixture->table->exists(['id' => 3]))->toBe(false);
    }),
    test('transaction manager cleans a manual savepoint left inside a nested scope', static function (DatabaseFixture $fixture): void {
        $manager = new TransactionManager($fixture->db);
        $manager->begin();
        expect(static fn() => $manager->transactional(static function () use ($fixture, $manager): void {
            $fixture->table->insert(['id' => 3, 'title' => 'invalid nested write', 'active' => true, 'views' => 0]);
            $manager->createSavepoint('manual_case');
        }))
            ->toThrow(LogicException::class);
        expect($fixture->table->exists(['id' => 3]))->toBe(false);
        expect($manager->depth())->toBe(1);
        $manager->rollBack();
    }),
    test('iterate fails on call and transaction refuses an unconsumed iterator', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $table = $fixture->table;
        $tableName = $fixture->tableName;
        expect(static fn() => $db->iterate("SELECT missing_column FROM $tableName"))->toThrow(PDOException::class);
        expect(static fn() => $db->transactional(static function (Database $tx) use ($table, $tableName): Generator {
            $table->delete(['id' => 1]);
            return $tx->iterate("SELECT id FROM $tableName");
        }))
            ->toThrow(LogicException::class);
        expect($table->count())->toBe(2);
    }),
    test('executeScript runs a complete SQLite script; execute ignores a trailing statement', static function (
        DatabaseFixture $fixture,
    ): void {
        if ($fixture->driver !== 'sqlite') {
            skip('SQLite-specific multi-statement regression');
        }
        $db = $fixture->db;
        $suffix = bin2hex(random_bytes(6));
        $tableName = 'kaly_script_' . $suffix;
        $indexName = 'idx_kaly_script_' . $suffix;
        $tailTable = $tableName . '_tail';
        try {
            $db->executeScript(
                "CREATE TABLE $tableName (id INTEGER PRIMARY KEY, status TEXT NOT NULL, published_at TEXT NULL);"
                . "CREATE INDEX $indexName ON $tableName (published_at) WHERE status = 'published'",
            );
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$indexName]))->toBe(1);

            $db->execute("CREATE TABLE $tailTable (id INTEGER PRIMARY KEY); INSERT INTO $tailTable (id) VALUES (1)");
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM $tailTable"))->toBe(0);
        } finally {
            $db->execute("DROP TABLE IF EXISTS $tableName");
            $db->execute("DROP TABLE IF EXISTS $tailTable");
        }
    }),
    test('executeScript discards result sets before the connection is reused', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $tableName = $fixture->tableName;
        $emulateBefore = $fixture->driver === 'mysql' ? $db->pdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES) : null;
        try {
            $db->executeScript(
                "SELECT id FROM $tableName WHERE id = 1;"
                . "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (82, 'script', TRUE, 0, NULL)",
            );
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM $tableName WHERE id = 82"))->toBe(1);
            expect((int) $db->fetchValue('SELECT 1'))->toBe(1);
            if ($fixture->driver === 'mysql') {
                expect($db->pdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES))->toBe($emulateBefore);
            }
        } finally {
            $db->execute("DELETE FROM $tableName WHERE id = 82");
        }
    }),
    test('executeScript runs several statements in order', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $tableName = $fixture->tableName;
        $script =
            "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (80, 'script', TRUE, 0, NULL);"
            . "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (81, 'script', TRUE, 0, NULL)";
        try {
            $db->executeScript($script);
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM $tableName WHERE id IN (80, 81)"))->toBe(2);
        } finally {
            $db->execute("DELETE FROM $tableName WHERE id IN (80, 81)");
        }
    }),
    test('executeScript stops at the first error and composes with transactional', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $tableName = $fixture->tableName;
        $script =
            "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (90, 'script', TRUE, 0, NULL);"
            . "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (91, 'script', TRUE, 0, NULL);"
            . 'INSERT INTO kaly_db_missing_script_table (id) VALUES (1)';
        $countSql = "SELECT COUNT(*) FROM $tableName WHERE id IN (90, 91)";

        expect(static fn() => $db->executeScript($script))->toThrow(PDOException::class);
        // PostgreSQL rolls back a failed simple multi-statement exec as one implicit transaction.
        $expectedAfterError = $fixture->driver === 'pgsql' ? 0 : 2;
        expect((int) $db->fetchValue($countSql))->toBe($expectedAfterError);
        $db->execute("DELETE FROM $tableName WHERE id IN (90, 91)");

        expect(static fn() => $db->transactional(static function (Database $tx) use ($script): void {
            $tx->executeScript($script);
        }))
            ->toThrow(PDOException::class);
        expect((int) $db->fetchValue($countSql))->toBe(0);
    }),
    test('executeFile runs several statements from a trusted file and composes with transactional', static function (
        DatabaseFixture $fixture,
    ): void {
        $db = $fixture->db;
        $tableName = $fixture->tableName;
        $path = tempnam(sys_get_temp_dir(), 'kaly-db-');
        if (!is_string($path)) {
            throw new RuntimeException('Could not create a temporary file');
        }
        file_put_contents(
            $path,
            "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (83, 'file', TRUE, 0, NULL);"
            . "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (84, 'file', TRUE, 0, NULL)",
        );
        try {
            $db->executeFile($path);
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM $tableName WHERE id IN (83, 84)"))->toBe(2);
        } finally {
            unlink($path);
            $db->execute("DELETE FROM $tableName WHERE id IN (83, 84)");
        }
        expect(static fn() => $db->executeFile($path))->toThrow(RuntimeException::class);
        file_put_contents(
            $path,
            "INSERT INTO $tableName (id, title, active, views, published_at) VALUES (83, 'file', TRUE, 0, NULL);"
            . 'INSERT INTO kaly_db_missing_file_table (id) VALUES (1)',
        );
        try {
            expect(static fn() => $db->transactional(static function (Database $tx) use ($path): void {
                $tx->executeFile($path);
            }))
                ->toThrow(PDOException::class);
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM $tableName WHERE id = 83"))->toBe(0);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }),
    test('lastInsertId returns the driver string', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $driver = $fixture->driver;
        $ids = 'kaly_db_ids_' . bin2hex(random_bytes(6));
        $column = match ($driver) {
            'pgsql' => 'id SERIAL PRIMARY KEY',
            'mysql' => 'id INTEGER AUTO_INCREMENT PRIMARY KEY',
            default => 'id INTEGER PRIMARY KEY',
        };
        $db->execute("CREATE TEMPORARY TABLE $ids ($column, label VARCHAR(20) NOT NULL)");
        $db->table($ids)->insert(['label' => 'a']);
        $db->table($ids)->insert(['label' => 'b']);
        $sequence = $driver === 'pgsql' ? (string) $db->fetchValue("SELECT pg_get_serial_sequence(?, 'id')", [$ids]) : null;
        expect($db->lastInsertId($sequence))->toBe('2');
    }),
];

$driver = DatabaseFixture::driverFromDsn();
return skipIf(
    getenv('KALY_DB_REQUIRE_DRIVER') !== '1' && !in_array($driver, PDO::getAvailableDrivers(), true),
    "Missing PDO driver $driver",
    $tests,
);
