<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Row;
use Kaly\Db\Tests\DatabaseFixture;

use function Kaly\Tests\expect;
use function Kaly\Tests\skip;
use function Kaly\Tests\skipIf;
use function Kaly\Tests\test;

final readonly class GetOrCreateTagRow
{
    public function __construct(
        public int $id,
        public int $tenantId,
        public string $name,
        public string $createdAt,
        public string $other,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row);
        return new self(
            id: $r->int('id'),
            tenantId: $r->int('tenant_id'),
            name: $r->string('name'),
            createdAt: $r->string('created_at'),
            other: $r->string('other'),
        );
    }
}

function getOrCreatePostgreSqlMajor(DatabaseFixture $fixture): int
{
    if ($fixture->driver !== 'pgsql') {
        return 0;
    }
    $version = $fixture->db->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
    $matches = [];
    if (preg_match('/\A(\d+)/', (string) $version, $matches) !== 1) {
        return 0;
    }
    return (int) $matches[1];
}

function requirePostgreSql19(DatabaseFixture $fixture): void
{
    if ($fixture->driver !== 'pgsql' || getOrCreatePostgreSqlMajor($fixture) < 19) {
        skip('getOrCreate currently requires PostgreSQL 19');
    }
}

function requirePostgreSqlConflictTarget(DatabaseFixture $fixture): void
{
    if ($fixture->driver !== 'pgsql') {
        skip('PostgreSQL conflict operation');
    }
}

function createGetOrCreateTable(Database $db, string $tableName): void
{
    $db->execute(
        "CREATE TABLE $tableName ("
        . 'id SERIAL PRIMARY KEY, '
        . 'tenant_id INTEGER NOT NULL, '
        . 'name VARCHAR(100) NOT NULL, '
        . "created_at VARCHAR(40) NOT NULL DEFAULT 'database-default', "
        . 'other VARCHAR(100) NOT NULL UNIQUE, '
        . 'UNIQUE (tenant_id, name)'
        . ')',
    );
}

function dropGetOrCreateTable(Database $db, string $tableName): void
{
    $db->execute("DROP TABLE IF EXISTS $tableName");
}

function connectAdditionalGetOrCreateDatabase(): Database
{
    return Database::connect(
        getenv('KALY_DB_TEST_DSN') ?: 'sqlite::memory:',
        getenv('KALY_DB_TEST_USER') ?: null,
        getenv('KALY_DB_TEST_PASSWORD') ?: null,
        options: [PDO::ATTR_EMULATE_PREPARES => false],
    );
}

function writeGetOrCreateProbeScript(): string
{
    $scriptPath = tempnam(sys_get_temp_dir(), 'kaly-goc-');
    if (!is_string($scriptPath)) {
        throw new RuntimeException('Could not create the concurrency probe');
    }
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    $script = <<<'PHP'
        <?php

        declare(strict_types=1);

        require %AUTOLOAD%;

        use Kaly\Db\Database;

        $db = Database::connect(
            getenv('KALY_DB_TEST_DSN') ?: '',
            getenv('KALY_DB_TEST_USER') ?: null,
            getenv('KALY_DB_TEST_PASSWORD') ?: null,
            options: [PDO::ATTR_EMULATE_PREPARES => false],
        );
        $pid = (string) $db->fetchValue('SELECT pg_backend_pid()');
        $temporaryReadyPath = $argv[2] . '.tmp';
        if (file_put_contents($temporaryReadyPath, $pid) === false || !rename($temporaryReadyPath, $argv[2])) {
            throw new RuntimeException('Could not publish the concurrency probe backend pid');
        }
        $table = $db->postgres()->table($argv[1]);
        $key = ['tenant_id' => 3, 'name' => 'race'];
        $values = ['other' => 'child', 'created_at' => 'child'];
        $row = match ($argv[4] ?? 'getOrCreate') {
            'insertIfNotExists' => $table->insertIfNotExists($key, $values),
            'upsert' => $table->upsert($key, $values, ['other', 'created_at']),
            'getOrCreate' => $table->getOrCreate($key, $values),
            default => throw new RuntimeException('Unknown concurrency probe operation'),
        };
        file_put_contents($argv[3], json_encode($row, JSON_THROW_ON_ERROR));
        PHP;
    $script = str_replace('%AUTOLOAD%', var_export($autoload, true), $script);
    file_put_contents($scriptPath, $script);
    return $scriptPath;
}

/**
 * @param non-empty-string $stdoutPath
 * @param non-empty-string $stderrPath
 * @return resource
 */
function startGetOrCreateProbe(
    string $scriptPath,
    string $tableName,
    string $readyPath,
    string $outputPath,
    string $stdoutPath,
    string $stderrPath,
    string $operation = 'getOrCreate',
): mixed {
    $pipes = [];
    $descriptors = [
        0 => [0 => 'pipe', 1 => 'r'],
        1 => [0 => 'file', 1 => $stdoutPath, 2 => 'w'],
        2 => [0 => 'file', 1 => $stderrPath, 2 => 'w'],
    ];
    $process = proc_open([PHP_BINARY, $scriptPath, $tableName, $readyPath, $outputPath, $operation], $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the concurrency probe');
    }
    $stdin = $pipes[0] ?? null;
    if (!is_resource($stdin)) {
        throw new RuntimeException('Could not close the concurrency probe input');
    }
    fclose($stdin);
    return $process;
}

/** @param resource $process */
function waitForGetOrCreateProbeReady(mixed $process, string $readyPath, string $stderrPath): int
{
    $deadline = microtime(true) + 5.0;
    while (!is_file($readyPath) && microtime(true) < $deadline) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        usleep(10_000);
    }
    clearstatcache(true, $readyPath);
    if (!is_file($readyPath)) {
        $stderr = is_file($stderrPath) ? file_get_contents($stderrPath) : '';
        throw new RuntimeException('Concurrency probe did not start: ' . (is_string($stderr) ? $stderr : ''));
    }
    $status = proc_get_status($process);
    expect($status['running'])->toBe(true);
    $pid = file_get_contents($readyPath);
    if (!is_string($pid) || preg_match('/\A[1-9][0-9]*\z/', $pid) !== 1) {
        throw new RuntimeException('Concurrency probe did not report its PostgreSQL backend pid');
    }
    return (int) $pid;
}

/** @param resource $process */
function waitForGetOrCreateProbeExit(mixed $process): void
{
    $deadline = microtime(true) + 5.0;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            return;
        }
        usleep(10_000);
    } while (microtime(true) < $deadline);
    proc_terminate($process);
    throw new RuntimeException('Concurrency probe stayed blocked after commit');
}

/**
 * @return array{payload:mixed,row:array<string,mixed>|null,count:int}
 */
function runPostgreSqlConflictConcurrencyProbe(Database $db, string $operation): array
{
    $tableName = 'kaly_goc_cc_' . bin2hex(random_bytes(6));
    createGetOrCreateTable($db, $tableName);
    $scriptPath = writeGetOrCreateProbeScript();
    $suffix = bin2hex(random_bytes(6));
    $readyPath = sys_get_temp_dir() . '/kaly-goc-ready-' . $suffix;
    $outputPath = sys_get_temp_dir() . '/kaly-goc-output-' . $suffix;
    /** @var non-empty-string $stdoutPath */
    $stdoutPath = sys_get_temp_dir() . '/kaly-goc-stdout-' . $suffix;
    /** @var non-empty-string $stderrPath */
    $stderrPath = sys_get_temp_dir() . '/kaly-goc-stderr-' . $suffix;
    $process = null;
    try {
        $db->transactional(static function (Database $tx) use (
            $tableName,
            $scriptPath,
            $readyPath,
            $outputPath,
            $stdoutPath,
            $stderrPath,
            $operation,
            &$process,
        ): void {
            $tx->table($tableName)->insert([
                'tenant_id' => 3,
                'name' => 'race',
                'other' => 'parent',
                'created_at' => 'parent',
            ]);
            $process = startGetOrCreateProbe($scriptPath, $tableName, $readyPath, $outputPath, $stdoutPath, $stderrPath, $operation);
            $childPid = waitForGetOrCreateProbeReady($process, $readyPath, $stderrPath);
            $parentPid = (int) $tx->fetchValue('SELECT pg_backend_pid()');
            $deadline = microtime(true) + 5.0;
            do {
                $blocked =
                    (int) $tx->fetchValue('SELECT COUNT(*) FROM pg_stat_activity WHERE pid = ? AND ? = ANY (pg_blocking_pids(pid))', [
                        $childPid,
                        $parentPid,
                    ]);
                if ($blocked === 1) {
                    break;
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);
            expect($blocked)->toBe(1);

            // Leaving this callback commits while the child is blocked on the uncommitted key.
        });
        if (!is_resource($process)) {
            throw new RuntimeException('Concurrency probe was not started');
        }
        waitForGetOrCreateProbeExit($process);

        $output = is_file($outputPath) ? file_get_contents($outputPath) : false;
        $stderr = is_file($stderrPath) ? file_get_contents($stderrPath) : '';
        if (!is_string($output) || $output === '') {
            throw new RuntimeException('Missing concurrency probe output; stderr: ' . (is_string($stderr) ? $stderr : ''));
        }
        $payload = json_decode($output, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException(
                'Invalid concurrency probe output: ' . var_export($output, true) . ' stderr: ' . var_export($stderr, true),
            );
        }
        $row = $db->fetchOne("SELECT other, created_at FROM $tableName WHERE tenant_id = 3 AND name = 'race'");
        $count = (int) $db->fetchValue("SELECT COUNT(*) FROM $tableName");
        return ['payload' => $payload, 'row' => $row, 'count' => $count];
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        foreach ([$scriptPath, $readyPath, $outputPath, $stdoutPath, $stderrPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        dropGetOrCreateTable($db, $tableName);
    }
}

$tests = [
    test('get-or-create maps composite keys defaults existing rows and constraint errors', static function (
        DatabaseFixture $fixture,
    ): void {
        requirePostgreSql19($fixture);
        $db = $fixture->db;
        $tableName = 'kaly_goc_' . bin2hex(random_bytes(6));
        createGetOrCreateTable($db, $tableName);
        try {
            $table = $db->postgres()->table($tableName, map: GetOrCreateTagRow::fromRow(...));
            $created = $table->getOrCreate(['tenant_id' => 1, 'name' => 'php'], ['other' => 'first']);
            expect($created instanceof GetOrCreateTagRow)->toBe(true);
            expect($created->id)->toBe(1);
            expect($created->tenantId)->toBe(1);
            expect($created->createdAt)->toBe('database-default');

            $existing = $table->getOrCreate(['tenant_id' => 1, 'name' => 'php'], ['other' => 'second', 'created_at' => 'must-not-update']);
            expect($existing->id)->toBe(1);
            expect($existing->createdAt)->toBe('database-default');
            expect($existing->other)->toBe('first');

            // The conflicting attempt consumed a sequence value even though no row was inserted.
            $next = $table->getOrCreate(['tenant_id' => 1, 'name' => 'next'], ['other' => 'third']);
            expect($next->id)->toBe(3);

            // PostgreSQL does not specify which unique index detects a row conflicting with both
            // the target key and another constraint. Either native outcome is valid; the existing
            // row must never be updated and no partial row may appear.
            try {
                $simultaneous = $table->getOrCreate(['tenant_id' => 1, 'name' => 'php'], ['other' => 'third']);
                expect($simultaneous->id)->toBe(1);
                expect($simultaneous->other)->toBe('first');
            } catch (PDOException $exception) {
                expect($exception->getCode())->toBe('23505');
            }
            expect($table->fetchOneBy(['tenant_id' => 1, 'name' => 'php'])?->other)->toBe('first');
            expect($table->count())->toBe(2);

            expect(static fn() => $table->getOrCreate(['tenant_id' => 1, 'name' => 'other-key'], ['other' => 'first']))
                ->toThrow(PDOException::class);
            expect(static fn() => $table->getOrCreate(['name' => 'missing-composite-part'], ['other' => 'unused']))
                ->toThrow(PDOException::class);
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('insert-if-not-exists reports insertion without mapping or updating existing rows', static function (
        DatabaseFixture $fixture,
    ): void {
        requirePostgreSqlConflictTarget($fixture);
        $db = $fixture->db;
        $tableName = 'kaly_goc_iine_' . bin2hex(random_bytes(6));
        createGetOrCreateTable($db, $tableName);
        try {
            $table = $db->postgres()->table($tableName, map: static function (): never {
                throw new LogicException('insertIfNotExists must not map a row');
            });
            expect($table->insertIfNotExists(['tenant_id' => 1, 'name' => 'php'], ['other' => 'first']))->toBe(true);
            expect($table->insertIfNotExists(['tenant_id' => 1, 'name' => 'php'], ['other' => 'second', 'created_at' => 'must-not-update']))
                ->toBe(false);

            $row = $db->fetchOne("SELECT id, created_at, other FROM $tableName WHERE tenant_id = 1 AND name = 'php'");
            expect((int) ($row['id'] ?? 0))->toBe(1);
            expect($row['created_at'] ?? null)->toBe('database-default');
            expect($row['other'] ?? null)->toBe('first');

            // The conflicting attempt consumed a sequence value even though no row was inserted.
            expect($table->insertIfNotExists(['tenant_id' => 1, 'name' => 'next'], ['other' => 'third']))->toBe(true);
            $next = $db->fetchOne("SELECT id FROM $tableName WHERE tenant_id = 1 AND name = 'next'");
            expect((int) ($next['id'] ?? 0))->toBe(3);

            expect(static fn() => $table->insertIfNotExists(['tenant_id' => 1, 'name' => 'other-key'], ['other' => 'first']))
                ->toThrow(PDOException::class);
            expect(static fn() => $table->insertIfNotExists(['name' => 'missing-composite-part'], ['other' => 'unused']))
                ->toThrow(PDOException::class);
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('upsert updates only explicit columns and preserves omitted initialization values', static function (
        DatabaseFixture $fixture,
    ): void {
        requirePostgreSqlConflictTarget($fixture);
        $db = $fixture->db;
        $tableName = 'kaly_goc_upsert_' . bin2hex(random_bytes(6));
        createGetOrCreateTable($db, $tableName);
        try {
            $table = $db->postgres()->table($tableName);
            expect($table->upsert(
                ['tenant_id' => 1, 'name' => 'php'],
                ['other' => 'first', 'created_at' => 'initial'],
                ['other', 'created_at'],
            ))
                ->toBe(1);
            expect($table->upsert(['tenant_id' => 1, 'name' => 'php'], ['other' => 'second', 'created_at' => 'must-not-update'], ['other']))
                ->toBe(1);

            $row = $db->fetchOne("SELECT id, created_at, other FROM $tableName WHERE tenant_id = 1 AND name = 'php'");
            expect((int) ($row['id'] ?? 0))->toBe(1);
            expect($row['created_at'] ?? null)->toBe('initial');
            expect($row['other'] ?? null)->toBe('second');

            expect(static fn() => $table->upsert(
                ['tenant_id' => 1, 'name' => 'other-key'],
                ['other' => 'second', 'created_at' => 'new'],
                ['other'],
            ))
                ->toThrow(PDOException::class);
            expect(static fn() => $table->upsert(['name' => 'missing-composite-part'], ['other' => 'unused'], ['other']))
                ->toThrow(PDOException::class);
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('get-or-create participates in an existing transaction without owning it', static function (DatabaseFixture $fixture): void {
        requirePostgreSql19($fixture);
        $db = $fixture->db;
        $tableName = 'kaly_goc_tx_' . bin2hex(random_bytes(6));
        createGetOrCreateTable($db, $tableName);
        try {
            $db->transactional(static function (Database $tx) use ($tableName): void {
                $table = $tx->postgres()->table($tableName);
                $row = $table->getOrCreate(['tenant_id' => 2, 'name' => 'transaction'], ['other' => 'tx']);
                expect($row['other'] ?? null)->toBe('tx');
                expect($table->fetchOneBy(['tenant_id' => 2, 'name' => 'transaction'])['other'] ?? null)->toBe('tx');
            });
            $table = $db->table($tableName);
            expect($table->fetchOneBy(['tenant_id' => 2, 'name' => 'transaction'])['other'] ?? null)->toBe('tx');

            expect(static fn() => $db->transactional(static function (Database $tx) use ($tableName): never {
                $tx->postgres()->table($tableName)->getOrCreate(['tenant_id' => 2, 'name' => 'rollback'], ['other' => 'rollback']);
                throw new DomainException('rollback get-or-create');
            }))
                ->toThrow(DomainException::class);
            expect($table->fetchOneBy(['tenant_id' => 2, 'name' => 'rollback']))->toBe(null);
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('PostgreSQL conflict operations are atomic across two connections', static function (DatabaseFixture $fixture): void {
        requirePostgreSqlConflictTarget($fixture);
        $operations = ['insertIfNotExists', 'upsert'];
        if (getOrCreatePostgreSqlMajor($fixture) >= 19) {
            $operations[] = 'getOrCreate';
        }

        foreach ($operations as $operation) {
            $result = runPostgreSqlConflictConcurrencyProbe($fixture->db, $operation);
            expect($result['count'])->toBe(1);
            $row = $result['row'];
            if (!is_array($row)) {
                throw new RuntimeException('The conflict concurrency probe did not leave exactly one row');
            }

            if ($operation === 'getOrCreate') {
                $payload = $result['payload'];
                if (!is_array($payload)) {
                    throw new RuntimeException('getOrCreate concurrency probe did not return a row');
                }
                expect($payload['other'] ?? null)->toBe('parent');
                expect($payload['created_at'] ?? null)->toBe('parent');
                expect($row['other'] ?? null)->toBe('parent');
                expect($row['created_at'] ?? null)->toBe('parent');
            } elseif ($operation === 'insertIfNotExists') {
                expect($result['payload'])->toBe(false);
                expect($row['other'] ?? null)->toBe('parent');
                expect($row['created_at'] ?? null)->toBe('parent');
            } else {
                expect($result['payload'])->toBe(1);
                expect($row['other'] ?? null)->toBe('child');
                expect($row['created_at'] ?? null)->toBe('child');
            }
        }
    }),
    test('PostgreSQL 18 insert-or-select fallback keeps an autocommit deletion gap', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql' || getOrCreatePostgreSqlMajor($fixture) >= 19) {
            skip('PostgreSQL 18 fallback evaluation');
        }
        $db = $fixture->db;
        $tableName = 'kaly_goc_pg18_' . bin2hex(random_bytes(6));
        createGetOrCreateTable($db, $tableName);
        $second = connectAdditionalGetOrCreateDatabase();
        try {
            $db->table($tableName)->insert(['tenant_id' => 5, 'name' => 'gap', 'other' => 'gap']);
            $inserted = $db->fetchOne(
                "INSERT INTO $tableName (tenant_id, name, other) VALUES (5, 'gap', 'ignored') "
                . 'ON CONFLICT (tenant_id, name) DO NOTHING RETURNING *',
            );
            expect($inserted)->toBe(null);

            // Another connection can delete the row before the fallback's separate read.
            $second->execute("DELETE FROM $tableName WHERE tenant_id = 5 AND name = 'gap'");
            expect($db->fetchOne("SELECT * FROM $tableName WHERE tenant_id = 5 AND name = 'gap'"))->toBe(null);
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('SQLite insert-or-select fallback keeps an autocommit deletion gap', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'sqlite') {
            skip('SQLite fallback evaluation');
        }
        $path = tempnam(sys_get_temp_dir(), 'kaly-goc-sqlite-');
        if (!is_string($path)) {
            throw new RuntimeException('Could not create the SQLite fallback probe');
        }
        unlink($path);
        $first = Database::connect('sqlite:' . $path);
        $second = Database::connect('sqlite:' . $path);
        try {
            $first->execute('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE)');
            $first->execute("INSERT INTO tags (name) VALUES ('gap')");
            $inserted = $first->fetchOne("INSERT INTO tags (name) VALUES ('gap') ON CONFLICT (name) DO NOTHING RETURNING *");
            expect($inserted)->toBe(null);

            // Another connection can delete the row before the fallback's separate read.
            $second->execute("DELETE FROM tags WHERE name = 'gap'");
            expect($first->fetchOne("SELECT * FROM tags WHERE name = 'gap'"))->toBe(null);
        } finally {
            unset($first, $second);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }),
    test('MySQL duplicate interception cannot identify the violated unique constraint', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'mysql') {
            skip('MySQL fallback evaluation');
        }
        $db = $fixture->db;
        $tableName = 'kaly_goc_mysql_' . bin2hex(random_bytes(6));
        $db->execute(
            "CREATE TABLE $tableName ("
            . 'id INTEGER PRIMARY KEY, '
            . 'email VARCHAR(255) NOT NULL UNIQUE, '
            . 'username VARCHAR(255) NOT NULL UNIQUE'
            . ')',
        );
        try {
            $table = $db->table($tableName);
            $table->insert(['id' => 1, 'email' => 'alice@example.com', 'username' => 'alice']);
            $table->insert(['id' => 2, 'email' => 'bob@example.com', 'username' => 'bob']);

            $error = null;
            try {
                $table->insert(['id' => 3, 'email' => 'alice@example.com', 'username' => 'bob']);
            } catch (PDOException $exception) {
                $error = $exception;
            }
            expect($error instanceof PDOException)->toBe(true);
            expect($error?->errorInfo[1] ?? null)->toBe(1062);

            // The naive fallback would now find Alice and hide the username conflict with Bob.
            expect($table->fetchOneBy(['email' => 'alice@example.com'])['username'] ?? null)->toBe('alice');
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('MySQL repeatable-read hides a concurrently inserted duplicate from the fallback read', static function (
        DatabaseFixture $fixture,
    ): void {
        if ($fixture->driver !== 'mysql') {
            skip('MySQL isolation fallback evaluation');
        }
        $db = $fixture->db;
        $second = connectAdditionalGetOrCreateDatabase();
        $tableName = 'kaly_goc_iso_' . bin2hex(random_bytes(6));
        $db->execute(
            "CREATE TABLE $tableName ("
            . 'id INTEGER PRIMARY KEY, '
            . 'email VARCHAR(255) NOT NULL UNIQUE, '
            . 'username VARCHAR(255) NOT NULL UNIQUE'
            . ')',
        );
        try {
            foreach (['REPEATABLE READ' => false, 'READ COMMITTED' => true] as $isolation => $expectedVisible) {
                $email = str_replace(' ', '-', strtolower($isolation)) . '@example.com';
                $db->execute("SET TRANSACTION ISOLATION LEVEL $isolation");
                $db->pdo()->beginTransaction();
                try {
                    // Establish the snapshot before the other connection commits the row.
                    expect((int) $db->fetchValue("SELECT COUNT(*) FROM $tableName"))->toBe(0);
                    $second->table($tableName)->insert(['id' => 10, 'email' => $email, 'username' => $isolation]);

                    $error = null;
                    try {
                        $db->table($tableName)->insert(['id' => 11, 'email' => $email, 'username' => 'fallback']);
                    } catch (PDOException $exception) {
                        $error = $exception;
                    }
                    expect($error instanceof PDOException)->toBe(true);
                    expect($error?->errorInfo[1] ?? null)->toBe(1062);
                    expect($db->table($tableName)->fetchOneBy(['email' => $email]) !== null)->toBe($expectedVisible);
                } finally {
                    if ($db->pdo()->inTransaction()) {
                        $db->pdo()->rollBack();
                    }
                    $second->execute("DELETE FROM $tableName");
                }
            }
        } finally {
            dropGetOrCreateTable($db, $tableName);
        }
    }),
    test('PostgreSQL versions differ natively on ON CONFLICT DO SELECT', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql') {
            skip('PostgreSQL syntax matrix');
        }
        $db = $fixture->db;
        $tableName = 'kaly_goc_syntax_' . bin2hex(random_bytes(6));
        $db->execute("CREATE TEMPORARY TABLE $tableName (id INTEGER PRIMARY KEY, name VARCHAR(20) NOT NULL UNIQUE)");
        $sql = "INSERT INTO $tableName (id, name) VALUES (1, 'php') ON CONFLICT (name) DO SELECT RETURNING *";
        if (getOrCreatePostgreSqlMajor($fixture) >= 19) {
            expect($db->fetchOne($sql)['name'] ?? null)->toBe('php');
        } else {
            expect(static fn() => $db->fetchOne($sql))->toThrow(PDOException::class);
        }
    }),
    test('before-insert triggers run when conflict operations select or update existing rows', static function (
        DatabaseFixture $fixture,
    ): void {
        requirePostgreSqlConflictTarget($fixture);
        $db = $fixture->db;
        $tableName = 'kaly_goc_trig_' . bin2hex(random_bytes(6));
        $logTable = $tableName . '_log';
        $functionName = $tableName . '_fn';
        createGetOrCreateTable($db, $tableName);
        try {
            $db->execute("CREATE TABLE $logTable (name VARCHAR(100) NOT NULL)");
            $db->execute(
                "CREATE FUNCTION $functionName() RETURNS trigger LANGUAGE plpgsql AS "
                . '$trigger$ BEGIN INSERT INTO '
                . $logTable
                . ' (name) VALUES (NEW.name); RETURN NEW; END; $trigger$',
            );
            $db->execute("CREATE TRIGGER {$tableName}_before BEFORE INSERT ON $tableName FOR EACH ROW EXECUTE FUNCTION $functionName()");

            $table = $db->postgres()->table($tableName);
            $key = ['tenant_id' => 4, 'name' => 'triggered'];
            $table->insertIfNotExists($key, ['other' => 'one']);
            $table->insertIfNotExists($key, ['other' => 'two']);
            $table->upsert($key, ['other' => 'three'], ['other']);
            $expected = 3;
            if (getOrCreatePostgreSqlMajor($fixture) >= 19) {
                $table->getOrCreate($key, ['other' => 'four']);
                $expected = 4;
            }
            expect((int) $db->fetchValue("SELECT COUNT(*) FROM $logTable WHERE name = 'triggered'"))->toBe($expected);
        } finally {
            $db->execute("DROP TABLE IF EXISTS $logTable");
            dropGetOrCreateTable($db, $tableName);
            $db->execute("DROP FUNCTION IF EXISTS $functionName()");
        }
    }),
    test('engines without PostgreSQL 19 fail explicitly before executing SQL', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver === 'pgsql' && getOrCreatePostgreSqlMajor($fixture) >= 19) {
            skip('PostgreSQL 19 is supported');
        }
        $table = $fixture->db->postgres()->table($fixture->tableName);
        expect(static fn() => $table->getOrCreate(['id' => 1]))->toThrow(LogicException::class);
    }),
];

$driver = DatabaseFixture::driverFromDsn();
return skipIf(
    getenv('KALY_DB_REQUIRE_DRIVER') !== '1' && !in_array($driver, PDO::getAvailableDrivers(), true),
    "Missing PDO driver $driver",
    $tests,
);
