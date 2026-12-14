<?php

declare(strict_types=1);

namespace Kaly\Db;

use Closure;
use Generator;
use InvalidArgumentException;
use Kaly\Db\Internal\CrudSql;
use Kaly\Db\Internal\Identifier;
use Kaly\Db\Internal\ParameterBinder;
use Kaly\Db\Internal\ParameterFingerprint;
use Kaly\Db\Postgres\PostgresTableFactory;
use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;
use UnderflowException;
use UnexpectedValueException;

/** A PDO companion. Sequential use only; no connection pool or ORM state. */
final class Database
{
    private ?PDO $handle = null;
    private ?CrudSql $crud = null;
    private bool $poisoned = false;
    private readonly ParameterBinder $binder;

    /**
     * @param PDO|Closure():PDO $pdo A handle or factory. A returned handle is cached; a factory failure may be retried.
     * @param list<ParameterEncoder> $encoders
     * @param (Closure(QueryEvent):void)|null $observer
     */
    public function __construct(
        private readonly PDO|Closure $pdo,
        array $encoders = [],
        private readonly ?Closure $observer = null,
        private readonly bool $parameterFingerprints = false,
    ) {
        $this->binder = new ParameterBinder($encoders);
    }

    /**
     * Lazy connection from a DSN: `PDO::connect()` runs on first use, with `ERRMODE_EXCEPTION`.
     * Options are passed to PDO as given, except an incompatible error mode is rejected. Nothing else is configured for you.
     * @param array<int,mixed> $options
     * @param list<ParameterEncoder> $encoders
     * @param (Closure(QueryEvent):void)|null $observer
     */
    public static function connect(
        string $dsn,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
        array $options = [],
        array $encoders = [],
        ?Closure $observer = null,
        bool $parameterFingerprints = false,
    ): self {
        if (array_key_exists(PDO::ATTR_ERRMODE, $options) && $options[PDO::ATTR_ERRMODE] !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('Database::connect requires PDO::ERRMODE_EXCEPTION');
        }
        $options += [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        return new self(
            static fn(): PDO => PDO::connect($dsn, $username, $password, $options),
            $encoders,
            $observer,
            $parameterFingerprints,
        );
    }

    public function pdo(): PDO
    {
        if ($this->poisoned) {
            throw new LogicException('Database handle is unusable after a failed rollback');
        }
        if ($this->handle === null) {
            // Pin a returned handle before validating it: an invalid handle must not
            // make later operations silently resolve a different connection.
            $this->handle = $this->pdo instanceof PDO ? $this->pdo : ($this->pdo)();
        }
        if ($this->handle->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Database requires PDO::ERRMODE_EXCEPTION');
        }
        return $this->handle;
    }

    /**
     * Executed statement; caller owns its cursor.
     * @param array<array-key,mixed> $params
     */
    public function perform(string $sql, array $params = []): PDOStatement
    {
        $pdo = $this->pdo();
        $started = $this->observer === null ? 0.0 : (float) hrtime(true);
        $error = null;
        try {
            $statement = $pdo->prepare($sql);
            if ($statement === false) {
                throw new RuntimeException('Could not prepare statement');
            }
            $fingerprint = null;
            if ($this->observer !== null && $this->parameterFingerprints) {
                $encoded = $this->binder->encodeAll($params);
                $fingerprint = ParameterFingerprint::hash($encoded);
                $this->binder->bindEncoded($statement, $encoded);
            } else {
                $this->binder->bind($statement, $params);
            }
            if (!$statement->execute()) {
                throw new RuntimeException('Could not execute statement');
            }
            return $statement;
        } catch (Throwable $failure) {
            $error = $failure;
            throw $failure;
        } finally {
            $this->observe($sql, $started, $error, $fingerprint ?? null);
        }
    }

    /**
     * Exactly one SQL statement. Trailing statements are driver-dependent:
     * SQLite ignores them, PostgreSQL rejects them. Use executeScript() for trusted scripts.
     * @param array<array-key,mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->perform($sql, $params);
        $failure = null;
        try {
            return $statement->rowCount();
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
    }

    /**
     * Run a trusted native SQL script: several statements, no bound parameters.
     * Takes SQL text, never a file path: use executeFile() to run a file.
     * Result rows are discarded. Statements run in order through the driver and stop at the first error.
     * Whether earlier effects persist after an error is driver-dependent.
     * Not wrapped in a transaction: compose with transactional() when the script must be atomic.
     * Never build a script from user input.
     */
    public function executeScript(string $sql): void
    {
        $pdo = $this->pdo();
        $started = $this->observer === null ? 0.0 : (float) hrtime(true);
        $error = null;
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $this->executeMysqlScript($pdo, $sql);
            } elseif ($pdo->exec($sql) === false) {
                throw new RuntimeException('Could not execute SQL script');
            }
        } catch (Throwable $failure) {
            $error = $failure;
            throw $failure;
        } finally {
            $this->observe($sql, $started, $error);
        }
    }

    /**
     * Read a trusted SQL file and run it exactly like executeScript() on its contents.
     * The path is passed to the filesystem as given (absolute, or relative to the current
     * working directory); there is no base directory, sandbox or path allowlist, so only
     * ever pass developer-controlled paths. A missing or unreadable file fails with
     * RuntimeException before any connection is resolved and emits no observer event.
     * @throws RuntimeException When $path is not a readable file.
     */
    public function executeFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('SQL file is not a readable file: ' . $path);
        }
        $sql = @file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException('Cannot read SQL file: ' . $path);
        }
        $this->executeScript($sql);
    }

    /**
     * PDO::exec() leaves MySQL result sets pending without a statement to close.
     * Query mode exposes them so they can be drained before the connection is reused.
     */
    private function executeMysqlScript(PDO $pdo, string $sql): void
    {
        // With emulated prepares off, MySQL rejects multi-statement query(). Enable
        // emulation only while draining; scripts have no parameters to coerce.
        $restorePrepares = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false;
        if ($restorePrepares) {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        }
        try {
            $statement = $pdo->query($sql);
            if ($statement === false) {
                throw new RuntimeException('Could not execute SQL script');
            }
            $failure = null;
            try {
                $statement->closeCursor();
                while ($statement->nextRowset()) {
                    $statement->closeCursor();
                }
            } catch (Throwable $error) {
                $failure = $error;
                throw $error;
            } finally {
                self::closeCursor($statement, $failure);
            }
        } finally {
            if ($restorePrepares) {
                $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            }
        }
    }

    /** Close failures must not replace an exception already in flight. */
    private static function closeCursor(PDOStatement $statement, ?Throwable $operationFailure): void
    {
        try {
            $statement->closeCursor();
        } catch (Throwable $closeFailure) {
            if ($operationFailure === null) {
                throw $closeFailure;
            }
        }
    }

    private function observe(string $sql, float $started, ?Throwable $error, ?string $parameterFingerprint = null): void
    {
        if ($this->observer === null) {
            return;
        }
        try {
            ($this->observer)(new QueryEvent($sql, (hrtime(true) - $started) / 1e6, $error, $parameterFingerprint));

            // @mago-expect lint:no-empty-catch-clause
        } catch (Throwable) {
            // Diagnostics must not change the result of a database operation.
        }
    }

    /**
     * First row, or null. Does not prove uniqueness.
     * @template T
     * @param array<array-key,mixed> $params
     * @param (callable(array<string,mixed>):T)|null $map
     * @return ($map is null ? array<string,mixed>|null : T|null)
     */
    public function fetchOne(string $sql, array $params = [], ?callable $map = null): mixed
    {
        $statement = $this->perform($sql, $params);
        $failure = null;
        try {
            /** @var array<string,mixed>|false $row */
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
        if ($row === false) {
            return null;
        }
        return $map === null ? $row : $map($row);
    }

    /**
     * @template T
     * @param array<array-key,mixed> $params
     * @param (callable(array<string,mixed>):T)|null $map
     * @return ($map is null ? list<array<string,mixed>> : list<T>)
     */
    public function fetchAll(string $sql, array $params = [], ?callable $map = null): array
    {
        $statement = $this->perform($sql, $params);
        $failure = null;
        try {
            /** @var list<array<string,mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
        return $map === null ? $rows : array_map($map, $rows);
    }

    /**
     * First column of first row. SQL NULL and false are preserved; no row throws.
     * @param array<array-key,mixed> $params
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $statement = $this->perform($sql, $params);
        $failure = null;
        try {
            /** @var list<mixed>|false $row */
            $row = $statement->fetch(PDO::FETCH_NUM);
            if ($row === false) {
                throw new UnderflowException('Expected a scalar result, got no row');
            }
            return $row[0];
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
    }

    /**
     * @param array<array-key,mixed> $params
     * @return list<mixed>
     */
    public function fetchColumn(string $sql, array $params = []): array
    {
        $statement = $this->perform($sql, $params);
        $failure = null;
        try {
            /** @var list<mixed> $values */
            $values = $statement->fetchAll(PDO::FETCH_COLUMN, 0);
            return $values;
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
    }

    /**
     * First two columns as key/value pairs; rejects duplicate PHP array keys.
     * @param array<array-key,mixed> $params
     * @return array<int|string,mixed>
     */
    public function fetchPairs(string $sql, array $params = []): array
    {
        $statement = $this->perform($sql, $params);
        $failure = null;
        try {
            if ($statement->columnCount() !== 2) {
                throw new UnexpectedValueException('fetchPairs expects exactly two columns');
            }
            $pairs = [];
            while (true) {
                /** @var array{0:mixed,1:mixed}|false $row */
                $row = $statement->fetch(PDO::FETCH_NUM);
                if ($row === false) {
                    break;
                }
                [$key, $value] = $row;
                if (!is_string($key) && !is_int($key) || array_key_exists($key, $pairs)) {
                    throw new UnexpectedValueException('Invalid or duplicate pair key');
                }
                $pairs[$key] = $value;
            }
            return $pairs;
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
    }

    /**
     * Executes immediately; rows are fetched lazily as the generator is consumed.
     * Not a guarantee of unbuffered driver I/O. Consume or destroy it before other work on the connection.
     * @template T
     * @param array<array-key,mixed> $params
     * @param (callable(array<string,mixed>):T)|null $map
     * @return ($map is null ? Generator<int,array<string,mixed>,void,void> : Generator<int,T,void,void>)
     */
    public function iterate(string $sql, array $params = [], ?callable $map = null): Generator
    {
        return self::rows($this->perform($sql, $params), $map);
    }

    /**
     * @param (callable(array<string,mixed>):mixed)|null $map
     * @return Generator<int,mixed,void,void>
     */
    private static function rows(PDOStatement $statement, ?callable $map): Generator
    {
        $failure = null;
        try {
            while (true) {
                /** @var array<string,mixed>|false $row */
                $row = $statement->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    return;
                }
                yield $map === null ? $row : $map($row);
            }
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            self::closeCursor($statement, $failure);
        }
    }

    /**
     * Strict top-level transaction. Callback must not manage the transaction or return deferred work.
     * @template T
     * @param callable(self):T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            throw new LogicException('Nested transactions are not supported');
        }
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Could not begin transaction');
        }
        try {
            $result = $operation($this);
            if ($result instanceof Generator) {
                unset($result);
                throw new LogicException('Consume generators inside the transaction callback');
            }
            if (!$pdo->inTransaction()) {
                throw new LogicException('Callback ended the transaction');
            }
            if (!$pdo->commit()) {
                throw new RuntimeException('Could not commit transaction');
            }
            return $result;
        } catch (Throwable $error) {
            $rollbackFailed = false;
            try {
                if ($pdo->inTransaction() && !$pdo->rollBack()) {
                    $rollbackFailed = true;
                }
            } catch (Throwable) {
                $rollbackFailed = true;
            }
            if ($rollbackFailed) {
                // Preserve the original failure and prevent reuse of a transactionally suspect handle.
                $this->poisoned = true;
            }
            throw $error;
        }
    }

    /**
     * Simple CRUD on a table. With `map`, every row read through the table uses that explicit mapper.
     * @template T
     * @param (callable(array<string,mixed>):T)|null $map
     * @return ($map is null ? Table<array<string,mixed>> : Table<T>)
     */
    public function table(string $name, ?callable $map = null): Table
    {
        if ($map === null) {
            return new Table($this, $name);
        }
        return new Table($this, $name, $map);
    }

    /**
     * PostgreSQL-specific table factory. Creating it does not connect or validate the server;
     * PostgreSQL operations validate the actual server when they run.
     */
    public function postgres(): PostgresTableFactory
    {
        return new PostgresTableFactory($this);
    }

    /**
     * PDO's last inserted ID, unconverted: a string, or false. Driver-specific;
     * PostgreSQL requires a sequence used in this session, and RETURNING is usually preferable.
     */
    public function lastInsertId(?string $name = null): string|false
    {
        return $this->pdo()->lastInsertId($name);
    }

    /**
     * @internal Encode one value through the same binder used by statement execution.
     */
    public function encodeParameter(mixed $value): Parameter
    {
        return $this->binder->encode($value);
    }

    /**
     * @internal SQL construction for Table, built once for the resolved handle.
     */
    public function crudSql(): CrudSql
    {
        if ($this->crud !== null) {
            return $this->crud;
        }
        $driver = $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver)) {
            throw new LogicException('PDO did not report a driver name');
        }
        return $this->crud = new CrudSql(new Identifier($driver));
    }
}
