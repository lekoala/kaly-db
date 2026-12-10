<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Parameter;
use Kaly\Db\ParameterEncoder;
use Kaly\Db\Postgres\PostgresTable;
use Kaly\Db\QueryEvent;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

/** A tiny statement double verifies binding/fetch/cleanup without claiming driver coverage. */
final class RecordingStatement extends PDOStatement
{
    public array $bindings = [];
    /** @var list<array<string,mixed>> */
    public array $rows = [];
    public bool $closed = false;
    public bool $failClose = false;
    public int $rowsAffected = 1;

    public function __construct() {}

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];
        return true;
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->rows === []) {
            return false;
        }
        $row = array_shift($this->rows);
        return $mode === PDO::FETCH_NUM ? array_values($row) : $row;
    }

    public function closeCursor(): bool
    {
        $this->closed = true;
        if ($this->failClose) {
            throw new RuntimeException('close failed');
        }
        return true;
    }

    public function rowCount(): int
    {
        return $this->rowsAffected;
    }
}

final class RecordingPdo extends PDO
{
    public RecordingStatement $statement;
    public bool $active = false;
    public bool $failRollback = false;
    public bool $failBegin = false;
    public bool $failCommit = false;
    public bool $failPrepare = false;
    public bool $failExec = false;
    /** @var list<string> */
    public array $scripts = [];
    /** @var list<string> */
    public array $queries = [];
    public int $driverLookups = 0;
    public int $errmode = PDO::ERRMODE_EXCEPTION;
    public string $driver = 'sqlite';
    public string $serverVersion = '19.0';

    public function __construct()
    {
        $this->statement = new RecordingStatement();
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_ERRMODE) {
            return $this->errmode;
        }
        ++$this->driverLookups;
        if ($attribute === PDO::ATTR_SERVER_VERSION) {
            return $this->serverVersion;
        }
        return $this->driver;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->failPrepare) {
            throw new PDOException('prepare failed');
        }
        $this->queries[] = $query;
        return $this->statement;
    }

    public function exec(string $statement): int|false
    {
        $this->scripts[] = $statement;
        if ($this->failExec) {
            throw new PDOException('exec failed');
        }
        return 0;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $name === null ? '9223372036854775808' : false;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        if ($this->failBegin) {
            return false;
        }
        return $this->active = true;
    }

    public function commit(): bool
    {
        if ($this->failCommit) {
            return false;
        }
        $this->active = false;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->failRollback) {
            throw new RuntimeException('rollback failed');
        }
        $this->active = false;
        return true;
    }
}

return [
    test('construction is lazy; an empty batch does not connect', static function (): void {
        $calls = 0;
        $db = new Database(static function () use (&$calls): PDO {
            ++$calls;
            throw new RuntimeException('not connected');
        });
        $table = $db->table('posts');
        expect($table->insertMany([]))->toBe(0);
        expect($calls)->toBe(0);
        expect($db->pdo(...))->toThrow(RuntimeException::class);
        expect($calls)->toBe(1);
    }),

    test('connect() from a DSN is lazy and fails on first use', static function (): void {
        $db = Database::connect('kaly-missing-driver:nowhere', 'user', 'secret');
        $table = $db->table('posts');
        expect($table->insertMany([]))->toBe(0);
        expect($db->pdo(...))->toThrow(PDOException::class);
    }),

    test('connect() rejects an incompatible error mode immediately', static function (): void {
        expect(static fn() => Database::connect('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]))
            ->toThrow(InvalidArgumentException::class);
    }),

    test('a returned invalid handle stays pinned instead of resolving another one', static function (): void {
        $pdo = new RecordingPdo();
        $pdo->errmode = PDO::ERRMODE_SILENT;
        $calls = 0;
        $db = new Database(static function () use (&$calls, $pdo): PDO {
            ++$calls;
            return $pdo;
        });
        expect($db->pdo(...))->toThrow(LogicException::class);
        expect($db->pdo(...))->toThrow(LogicException::class);
        expect($calls)->toBe(1);
    }),

    test('table names are validated before connecting', static function (): void {
        $calls = 0;
        $db = new Database(static function () use (&$calls): PDO {
            ++$calls;
            throw new RuntimeException('not connected');
        });
        expect(static fn() => $db->table('bad-name!'))->toThrow(InvalidArgumentException::class);
        expect($calls)->toBe(0);
    }),

    test('table construction with a mapper neither connects nor maps', static function (): void {
        $connections = 0;
        $mapped = 0;
        $db = new Database(static function () use (&$connections): PDO {
            ++$connections;
            throw new RuntimeException('not connected');
        });
        $db->table('posts', map: static function (array $row) use (&$mapped): array {
            ++$mapped;
            return $row;
        });
        expect($connections)->toBe(0);
        expect($mapped)->toBe(0);
    }),

    test('named and positional binding use PDO types', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $db->perform('SQL', ['active' => false, 'id' => 5]);
        expect($pdo->statement->bindings)->toBe([':active' => [false, PDO::PARAM_BOOL], ':id' => [5, PDO::PARAM_INT]]);
        $pdo->statement->bindings = [];
        $db->perform('SQL', [null, 'x']);
        expect($pdo->statement->bindings)->toBe([1 => [null, PDO::PARAM_NULL], 2 => ['x', PDO::PARAM_STR]]);
        expect(static fn() => $db->perform('SQL', [1 => 'x']))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $db->perform('SQL', [':id' => 1]))->toThrow(InvalidArgumentException::class);
    }),
    test('scalar false, null and missing row remain distinct; cursor closes', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $pdo->statement->rows = [['value' => false]];
        expect($db->fetchValue('SQL'))->toBe(false);
        expect($pdo->statement->closed)->toBe(true);
        $pdo->statement->rows = [['value' => null]];
        expect($db->fetchValue('SQL'))->toBe(null);
        expect(static fn() => $db->fetchValue('SQL'))->toThrow(UnderflowException::class);
    }),
    test('cursor close failure does not replace an operation failure', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $pdo->statement->failClose = true;
        expect(static fn() => $db->fetchValue('SQL'))->toThrow(UnderflowException::class);
        $pdo->statement->rows = [['value' => 1]];
        expect(static fn() => $db->fetchValue('SQL'))->toThrow(RuntimeException::class);
    }),
    test('transaction uses pinned factory, rejects nesting and preserves original error', static function (): void {
        $pdo = new RecordingPdo();
        $calls = 0;
        $db = new Database(static function () use (&$calls, $pdo): PDO {
            ++$calls;
            return $pdo;
        });
        expect($db->transactional(static function (Database $tx) use ($pdo): int {
            expect($tx->pdo())->toBe($pdo);
            expect($pdo->active)->toBe(true);
            expect(static fn() => $tx->transactional(static fn() => null))->toThrow(LogicException::class);
            return 7;
        }))
            ->toBe(7);
        expect($pdo->active)->toBe(false);
        expect($calls)->toBe(1);
        $pdo->failRollback = true;
        $error = new DomainException('original');
        try {
            $db->transactional(static fn() => throw $error);
        } catch (Throwable $actual) {
            expect($actual)->toBe($error);
            expect($db->pdo(...))->toThrow(LogicException::class);
            return;
        }
        throw new RuntimeException('Missing exception');
    }),
    test('transaction begin failure, commit failure and callback-ended transactions are rejected', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $pdo->failBegin = true;
        expect(static fn() => $db->transactional(static fn() => null))->toThrow(RuntimeException::class);
        expect($pdo->active)->toBe(false);

        $pdo->failBegin = false;
        expect(static fn() => $db->transactional(static function () use ($pdo): null {
            $pdo->commit();
            return null;
        }))
            ->toThrow(LogicException::class);
        expect($pdo->active)->toBe(false);

        $pdo->failCommit = true;
        expect(static fn() => $db->transactional(static fn() => null))->toThrow(RuntimeException::class);
        expect($pdo->active)->toBe(false);
        $db->pdo();
    }),
    test('observer does not measure lazy connection resolution', static function (): void {
        $events = 0;
        $db = new Database(static function (): PDO {
            throw new RuntimeException('connection failed');
        }, observer: static function () use (&$events): void {
            ++$events;
        });
        expect(static fn() => $db->perform('SQL'))->toThrow(RuntimeException::class);
        expect($events)->toBe(0);
    }),
    test('observer records failure and cannot change query outcome', static function (): void {
        $pdo = new RecordingPdo();
        $events = [];
        $db = new Database($pdo, observer: static function (QueryEvent $event) use (&$events): void {
            $events[] = $event;
            throw new RuntimeException('logger failed');
        });
        $db->perform('SQL');
        expect(static fn() => $db->perform('SQL', [[]]))->toThrow(InvalidArgumentException::class);
        expect(count($events))->toBe(2);
        expect($events[0]->error)->toBe(null);
        expect($events[1]->error instanceof InvalidArgumentException)->toBe(true);
    }),
    test('executeScript uses native exec and emits one event for the script', static function (): void {
        $pdo = new RecordingPdo();
        $events = [];
        $db = new Database($pdo, observer: static function (QueryEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $script = 'CREATE TABLE posts (id INTEGER); CREATE INDEX idx_posts_id ON posts (id)';
        $db->executeScript($script);
        expect($pdo->scripts)->toBe([$script]);
        expect(count($events))->toBe(1);
        expect($events[0]->sql)->toBe($script);
        expect($events[0]->error)->toBe(null);
        $pdo->failExec = true;
        expect(static fn() => $db->executeScript($script))->toThrow(PDOException::class);
        expect(count($events))->toBe(2);
        expect($events[1]->error instanceof PDOException)->toBe(true);
    }),
    test('executeFile reads the file and runs its contents like executeScript, with one event', static function (): void {
        $pdo = new RecordingPdo();
        $events = [];
        $db = new Database($pdo, observer: static function (QueryEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $script = 'CREATE TABLE posts (id INTEGER); INSERT INTO posts (id) VALUES (1)';
        $path = tempnam(sys_get_temp_dir(), 'kaly-db-');
        if (!is_string($path)) {
            throw new RuntimeException('Could not create a temporary file');
        }
        file_put_contents($path, $script);
        try {
            $db->executeFile($path);
        } finally {
            unlink($path);
        }
        expect($pdo->scripts)->toBe([$script]);
        expect(count($events))->toBe(1);
        expect($events[0]->sql)->toBe($script);
        expect($events[0]->error)->toBe(null);
    }),
    test('executeFile rejects a missing file or directory before connecting or observing', static function (): void {
        $calls = 0;
        $events = 0;
        $db = new Database(static function () use (&$calls): PDO {
            ++$calls;
            return new RecordingPdo();
        }, observer: static function (QueryEvent $event) use (&$events): void {
            ++$events;
        });
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaly-db-missing-' . bin2hex(random_bytes(6)) . '.sql';
        expect(static fn() => $db->executeFile($missing))->toThrow(RuntimeException::class);
        expect(static fn() => $db->executeFile(sys_get_temp_dir()))->toThrow(RuntimeException::class);
        expect($calls)->toBe(0);
        expect($events)->toBe(0);
    }),
    test('executeScript never treats its argument as a file path', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $path = tempnam(sys_get_temp_dir(), 'kaly-db-');
        if (!is_string($path)) {
            throw new RuntimeException('Could not create a temporary file');
        }
        file_put_contents($path, 'CREATE TABLE posts (id INTEGER)');
        try {
            $db->executeScript($path);
        } finally {
            unlink($path);
        }
        expect($pdo->scripts)->toBe([$path]);
    }),
    test('iteration closes cursor when generator is destroyed', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $pdo->statement->rows = [['id' => 1], ['id' => 2]];
        $iterator = $db->iterate('SQL', map: static fn(array $row): int => (int) $row['id']);
        expect($iterator->current())->toBe(1);
        unset($iterator);
        expect($pdo->statement->closed)->toBe(true);
    }),

    test('iterate executes on call, not on first consumption', static function (): void {
        $pdo = new RecordingPdo();
        $events = 0;
        $db = new Database($pdo, observer: static function () use (&$events): void {
            ++$events;
        });
        $pdo->failPrepare = true;
        expect(static fn() => $db->iterate('SQL'))->toThrow(PDOException::class);
        expect($events)->toBe(1);
        $pdo->failPrepare = false;
        $pdo->statement->rows = [['id' => 1]];
        $iterator = $db->iterate('SQL');
        expect($events)->toBe(2);
        expect(iterator_to_array($iterator))->toBe([['id' => 1]]);
        expect($pdo->statement->closed)->toBe(true);
    }),
    test('a transaction returning an iterator is rolled back', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        expect(static fn() => $db->transactional(static fn(Database $tx): Generator => $tx->iterate('SQL')))
            ->toThrow(LogicException::class);
        expect($pdo->active)->toBe(false);
    }),
    test('table truncate executes explicit whole-table SQL and guards mysql transactions', static function (): void {
        $pdo = new RecordingPdo();
        $db = new Database($pdo);
        $db->table('posts')->truncate();
        expect($pdo->queries)->toBe(['DELETE FROM "posts"']);

        $mysqlPdo = new RecordingPdo();
        $mysqlPdo->driver = 'mysql';
        $mysqlPdo->active = true;
        $mysqlDb = new Database($mysqlPdo);
        expect(static fn() => $mysqlDb->table('posts')->truncate())->toThrow(LogicException::class);
        expect($mysqlPdo->queries)->toBe([]);

        $mysqlPdo->active = false;
        $mysqlDb->table('posts')->truncate();
        expect($mysqlPdo->queries)->toBe(['TRUNCATE TABLE `posts`']);
    }),
    test('postgres table get-or-create requires PostgreSQL 19 and uses one returning statement', static function (): void {
        $pdo = new RecordingPdo();
        $pdo->driver = 'pgsql';
        $pdo->statement->rows = [['id' => 1, 'name' => 'php']];
        $db = new Database($pdo);
        $row = $db->postgres()->table('tags')->getOrCreate(['name' => 'php'], ['created_at' => 'now']);
        expect($row)->toBe(['id' => 1, 'name' => 'php']);
        expect($pdo->queries)->toBe([
            'INSERT INTO "tags" ("name", "created_at") VALUES (?, ?) ON CONFLICT ("name") DO SELECT RETURNING *',
        ]);
        expect($db->table('tags')->postgres())->toBeInstanceOf(PostgresTable::class);

        $oldPdo = new RecordingPdo();
        $oldPdo->driver = 'pgsql';
        $oldPdo->serverVersion = '18.3';
        expect(static fn() => new Database($oldPdo)
            ->postgres()
            ->table('tags')
            ->getOrCreate(['name' => 'php']))->toThrow(LogicException::class);
        expect($oldPdo->queries)->toBe([]);

        $sqlitePdo = new RecordingPdo();
        expect(static fn() => new Database($sqlitePdo)
            ->postgres()
            ->table('tags')
            ->getOrCreate(['name' => 'php']))->toThrow(LogicException::class);
        expect($sqlitePdo->queries)->toBe([]);

        $nullMappedPdo = new RecordingPdo();
        $nullMappedPdo->driver = 'pgsql';
        $nullMappedPdo->statement->rows = [['id' => 1, 'name' => 'php']];
        $nullMapped = new Database($nullMappedPdo)
            ->postgres()
            ->table('tags', map: static fn(array $row): null => null);
        expect($nullMapped->getOrCreate(['name' => 'php']))->toBe(null);
    }),
    test('postgres get-or-create rejects null keys after parameter encoding before execution', static function (): void {
        $encoder = new class implements ParameterEncoder {
            public function encode(object $value): ?Parameter
            {
                return $value instanceof stdClass ? Parameter::null() : null;
            }
        };
        $pdo = new RecordingPdo();
        $pdo->driver = 'pgsql';
        $table = new Database($pdo, [$encoder])
            ->postgres()
            ->table('tags');
        expect(static fn() => $table->getOrCreate(['name' => null]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $table->getOrCreate(['name' => Parameter::null()]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $table->getOrCreate(['name' => new stdClass()]))->toThrow(InvalidArgumentException::class);
        expect($pdo->queries)->toBe([]);
    }),
    test('postgres insert-if-not-exists and upsert use targeted conflict statements on PostgreSQL 9.5+', static function (): void {
        $pdo = new RecordingPdo();
        $pdo->driver = 'pgsql';
        $pdo->serverVersion = '18.3';
        $pdo->statement->rowsAffected = 0;
        $table = new Database($pdo)
            ->postgres()
            ->table('tags');
        expect($table->insertIfNotExists(['name' => 'php'], ['created_at' => 'now']))->toBe(false);
        expect($pdo->queries)->toBe([
            'INSERT INTO "tags" ("name", "created_at") VALUES (?, ?) ON CONFLICT ("name") DO NOTHING',
        ]);

        $pdo->queries = [];
        $pdo->statement->rowsAffected = 1;
        expect($table->upsert(['name' => 'php'], ['label' => 'PHP', 'created_at' => 'now'], ['label']))->toBe(1);
        expect($pdo->queries)->toBe([
            'INSERT INTO "tags" ("name", "label", "created_at") VALUES (?, ?, ?) ON CONFLICT ("name") DO UPDATE SET "label" = EXCLUDED."label"',
        ]);

        foreach (['9.4', 'not-a-version'] as $version) {
            $oldPdo = new RecordingPdo();
            $oldPdo->driver = 'pgsql';
            $oldPdo->serverVersion = $version;
            $oldTable = new Database($oldPdo)
                ->postgres()
                ->table('tags');
            expect(static fn() => $oldTable->insertIfNotExists(['name' => 'php']))->toThrow(LogicException::class);
            expect(static fn() => $oldTable->upsert(['name' => 'php'], ['label' => 'PHP'], ['label']))->toThrow(LogicException::class);
            expect($oldPdo->queries)->toBe([]);
        }

        $sqlitePdo = new RecordingPdo();
        $sqliteTable = new Database($sqlitePdo)
            ->postgres()
            ->table('tags');
        expect(static fn() => $sqliteTable->insertIfNotExists(['name' => 'php']))->toThrow(LogicException::class);
        expect(static fn() => $sqliteTable->upsert(['name' => 'php'], ['label' => 'PHP'], ['label']))->toThrow(LogicException::class);
        expect($sqlitePdo->queries)->toBe([]);
    }),
    test('CRUD SQL is built once per resolved handle; table() does not connect', static function (): void {
        $pdo = new RecordingPdo();
        $calls = 0;
        $db = new Database(static function () use (&$calls, $pdo): PDO {
            ++$calls;
            return $pdo;
        });
        $posts = $db->table('posts');
        $postgresPosts = $db->postgres()->table('posts');
        $postgresView = $posts->postgres();
        expect($postgresPosts)->toBeInstanceOf(PostgresTable::class);
        expect($postgresView)->toBeInstanceOf(PostgresTable::class);
        expect($calls)->toBe(0);
        $pdo->statement->rows = [['id' => 1]];
        expect($posts->fetchOneBy(['id' => 1]))->toBe(['id' => 1]);
        $posts->delete(['id' => 1]);
        $db->table('other')->update(['x' => 1], ['id' => 1]);
        expect($calls)->toBe(1);
        expect($pdo->driverLookups)->toBe(1);
        expect($db->crudSql())->toBe($db->crudSql());
    }),
    test('lastInsertId is passed through without integer conversion', static function (): void {
        $db = new Database(new RecordingPdo());
        expect($db->lastInsertId())->toBe('9223372036854775808');
        expect($db->lastInsertId('missing_seq'))->toBe(false);
    }),
];
