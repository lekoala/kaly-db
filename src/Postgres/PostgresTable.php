<?php

declare(strict_types=1);

namespace Kaly\Db\Postgres;

use InvalidArgumentException;
use Kaly\Db\Parameter;
use Kaly\Db\SqlFragment;
use Kaly\Db\Table;
use LogicException;
use PDO;
use RuntimeException;

/**
 * PostgreSQL-specific operations plus the common table contract.
 * @template T
 * @extends Table<T>
 */
final readonly class PostgresTable extends Table
{
    /**
     * Insert a row unless its conflict target already exists. PostgreSQL 9.5 or newer only:
     * the key must exactly match a usable non-partial unique index or constraint, must be
     * non-empty and cannot contain null or SQL expressions. Initialization values cannot
     * overwrite key columns and an existing row is never updated. Returns true only when
     * the row was inserted. Independent constraint errors fail explicitly. The insertion is
     * genuinely attempted: sequences may advance and BEFORE INSERT triggers may run even for an existing row.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     */
    public function insertIfNotExists(array $key, array $values = []): bool
    {
        $sql = $this->postgresSql();
        if (!$this->supportsPostgreSqlVersion(9, 5)) {
            throw new LogicException('insertIfNotExists requires PostgreSQL 9.5 or newer');
        }

        $query = $sql->insertIfNotExists($this->name, $this->encodeKey($key), $values);
        return $this->db->execute($query->sql, $query->params) === 1;
    }

    /**
     * Insert a row, or update explicitly listed columns from the proposed row when its conflict
     * target already exists. PostgreSQL 9.5 or newer only. `$values` initializes the inserted row;
     * omit initialization-only columns such as registered_at from `$update` to preserve them on
     * existing rows. Update columns must be present in `$values`, cannot be key columns and cannot be empty or duplicated.
     * Returns the driver-reported affected row count, normally 1 for this single-row statement.
     * Independent constraint errors fail explicitly; sequences may advance and BEFORE INSERT
     * triggers may run even when the update path is taken.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @param non-empty-list<string> $update
     */
    public function upsert(array $key, array $values, array $update): int
    {
        $sql = $this->postgresSql();
        if (!$this->supportsPostgreSqlVersion(9, 5)) {
            throw new LogicException('upsert requires PostgreSQL 9.5 or newer');
        }

        $query = $sql->upsert($this->name, $this->encodeKey($key), $values, $update);
        return $this->db->execute($query->sql, $query->params);
    }

    /**
     * Atomically insert a row or return the existing row conflicting on `$key`.
     * PostgreSQL 19 or newer only: the key must exactly match a usable non-partial unique index or constraint,
     * must be non-empty and cannot contain null. Initialization values cannot overwrite
     * key columns. An existing row is never updated; a missing matching unique index or an
     * unsupported server fails explicitly. PostgreSQL only guarantees the alternative select
     * when no independent error occurs: a simultaneous conflict on another unique constraint
     * may fail instead of returning the row selected by the target key.
     * No hidden transaction or retry is used. The insertion is genuinely attempted:
     * sequences may advance and BEFORE INSERT triggers may run even for an existing row.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @return T
     */
    public function getOrCreate(array $key, array $values = []): mixed
    {
        $sql = $this->postgresSql();
        if (!$this->supportsPostgreSqlVersion(19, 0)) {
            throw new LogicException('getOrCreate requires PostgreSQL 19 or newer');
        }

        $query = $sql->getOrCreate($this->name, $this->encodeKey($key), $values);
        $raw = $this->db->fetchOne($query->sql, $query->params);
        if ($raw === null) {
            throw new RuntimeException('getOrCreate did not return a row');
        }
        if ($this->map === null) {
            /** @var T $row */
            $row = $raw;
            return $row;
        }
        $map = $this->map;
        return $map($raw);
    }

    /**
     * @param non-empty-array<string,mixed> $key
     * @return non-empty-array<string,Parameter>
     */
    private function encodeKey(array $key): array
    {
        $parameters = [];
        foreach ($key as $column => $value) {
            if ($value instanceof SqlFragment) {
                throw new InvalidArgumentException('PostgreSQL conflict keys accept values only, not SQL expressions');
            }
            $parameter = $this->db->encodeParameter($value);
            if ($parameter->value === null) {
                throw new InvalidArgumentException('PostgreSQL conflict keys cannot contain null');
            }
            $parameters[$column] = $parameter;
        }
        return $parameters;
    }

    private function postgresSql(): PostgresSql
    {
        $crud = $this->db->crudSql();
        if ($crud->driver() !== 'pgsql') {
            throw new LogicException('PostgreSQL conflict operations require a PostgreSQL connection');
        }
        return new PostgresSql($crud);
    }

    private function supportsPostgreSqlVersion(int $requiredMajor, int $requiredMinor): bool
    {
        $version = $this->db->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!is_string($version) && !is_int($version) && !is_float($version)) {
            return false;
        }
        $matches = [];
        if (preg_match('/\A(\d+)(?:\.(\d+))?/', (string) $version, $matches) !== 1) {
            return false;
        }
        $major = (int) $matches[1];
        $minor = isset($matches[2]) ? (int) $matches[2] : 0;
        return $major > $requiredMajor || $major === $requiredMajor && $minor >= $requiredMinor;
    }
}
