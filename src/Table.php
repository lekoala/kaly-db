<?php

declare(strict_types=1);

namespace Kaly\Db;

use Closure;
use Kaly\Db\Internal\Identifier;
use LogicException;
use PDO;
use RuntimeException;
use UnexpectedValueException;

/**
 * Simple CRUD on a named table: AND-combined equality and IS NULL criteria.
 * Not a schema-aware repository or entity. Does not connect until an operation runs.
 * @template T
 */
final readonly class Table
{
    /**
     * Null means unmapped associative rows. Reads branch on null because passing the nullable
     * callable directly widens static analyzer inference to array|T.
     * @var (Closure(array<string,mixed>):T)|null
     */
    private ?Closure $map;

    /**
     * @param (callable(array<string,mixed>):T)|null $map
     */
    public function __construct(
        private Database $db,
        private string $name,
        ?callable $map = null,
    ) {
        Identifier::validateTableName($name);
        $this->map = $map === null ? null : Closure::fromCallable($map);
    }

    /**
     * All rows. Ordering is explicit: without `$orderBy`, the database chooses the order.
     * @param array<string,string> $orderBy
     * @return list<T>
     */
    public function fetchAll(array $orderBy = []): array
    {
        return $this->fetchBy([], $orderBy);
    }

    /**
     * Rows matching equality and IS NULL criteria combined with AND. Empty criteria select all rows.
     * Ordering is explicit: without `$orderBy`, the database chooses the order.
     * @param array<string,mixed> $where
     * @param array<string,string> $orderBy
     * @return list<T>
     */
    public function fetchBy(array $where = [], array $orderBy = [], ?int $limit = null, int $offset = 0): array
    {
        $query = $this->db->crudSql()->select($this->name, $where, $orderBy, $limit, $offset);
        if ($this->map === null) {
            /** @var list<T> $rows */
            $rows = $this->db->fetchAll($query->sql, $query->params);
            return $rows;
        }
        return $this->db->fetchAll($query->sql, $query->params, $this->map);
    }

    /**
     * First row matching equality and IS NULL criteria combined with AND, or null.
     * Does not prove uniqueness. Ordering is explicit: without `$orderBy`, first is database-defined.
     * A mapper returning null makes a present row indistinguishable from a missing row.
     * @param array<string,mixed> $where
     * @param array<string,string> $orderBy
     * @return T|null
     */
    public function fetchOneBy(array $where, array $orderBy = []): mixed
    {
        $query = $this->db->crudSql()->select($this->name, $where, $orderBy, 1, 0);
        if ($this->map === null) {
            /** @var T|null $row */
            $row = $this->db->fetchOne($query->sql, $query->params);
            return $row;
        }
        return $this->db->fetchOne($query->sql, $query->params, $this->map);
    }

    /**
     * Atomically insert a row or return the existing row conflicting on `$key`.
     * PostgreSQL 19 or newer only: the key must exactly match a usable non-partial unique index or constraint,
     * must be non-empty and cannot contain null. Initialization values cannot overwrite
     * key columns. An existing row is never updated; a conflict on another constraint,
     * a missing matching unique index or an unsupported server fails explicitly.
     * No hidden transaction or retry is used. The insertion is genuinely attempted:
     * sequences may advance and BEFORE INSERT triggers may run even for an existing row.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @return T
     */
    public function getOrCreate(array $key, array $values = []): mixed
    {
        $crud = $this->db->crudSql();
        $query = $crud->getOrCreate($this->name, $key, $values);
        if ($crud->driver() !== 'pgsql' || !$this->supportsPostgreSqlGetOrCreate()) {
            throw new LogicException('getOrCreate requires PostgreSQL 19 or newer');
        }

        if ($this->map === null) {
            /** @var T|null $row */
            $row = $this->db->fetchOne($query->sql, $query->params);
        } else {
            $row = $this->db->fetchOne($query->sql, $query->params, $this->map);
        }
        if ($row === null) {
            throw new RuntimeException('getOrCreate did not return a row');
        }
        return $row;
    }

    /**
     * @param array<string,mixed> $values
     */
    public function insert(array $values): int
    {
        return $this->insertMany([$values]);
    }

    /**
     * One statement; homogeneous columns; no auto-chunking. An empty batch does not connect.
     * @param list<array<string,mixed>> $rows
     */
    public function insertMany(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $query = $this->db->crudSql()->insert($this->name, $rows);
        return $this->db->execute($query->sql, $query->params);
    }

    /**
     * Updates every matching row. Both arrays must be non-empty: an empty `$where` would
     * update the whole table, so it is rejected (statically by Mago, and at runtime).
     * To update all rows on purpose, use native SQL: `$db->execute('UPDATE ...')`.
     * @param non-empty-array<string,mixed> $values
     * @param non-empty-array<string,mixed> $where
     */
    public function update(array $values, array $where): int
    {
        $query = $this->db->crudSql()->update($this->name, $values, $where);
        return $this->db->execute($query->sql, $query->params);
    }

    /**
     * Deletes every matching row. `$where` must be non-empty: an empty array would delete
     * the whole table, so it is rejected (statically by Mago, and at runtime).
     * To delete all rows on purpose, use truncate().
     * @param non-empty-array<string,mixed> $where
     */
    public function delete(array $where): int
    {
        $query = $this->db->crudSql()->delete($this->name, $where);
        return $this->db->execute($query->sql, $query->params);
    }

    /**
     * Deletes every row with the driver's native whole-table operation. No CASCADE,
     * sequence reset or foreign-key workaround is implied, and MySQL refuses an active
     * transaction because TRUNCATE would commit it implicitly.
     */
    public function truncate(): void
    {
        $crud = $this->db->crudSql();
        if ($crud->driver() === 'mysql' && $this->db->pdo()->inTransaction()) {
            throw new LogicException('MySQL truncate commits implicitly and cannot run inside a transaction');
        }
        $query = $crud->truncate($this->name);
        $this->db->execute($query->sql, $query->params);
    }

    /**
     * Count rows matching equality and IS NULL criteria combined with AND. Empty criteria count all rows.
     * @param array<string,mixed> $where
     */
    public function count(array $where = []): int
    {
        $query = $this->db->crudSql()->count($this->name, $where);
        $value = $this->db->fetchValue($query->sql, $query->params);
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }
        throw new UnexpectedValueException('Count does not fit in a PHP integer');
    }

    /**
     * Whether a row matches equality and IS NULL criteria combined with AND. Empty criteria check the whole table.
     * @param array<string,mixed> $where
     */
    public function exists(array $where = []): bool
    {
        $query = $this->db->crudSql()->exists($this->name, $where);
        return $this->db->fetchOne($query->sql, $query->params) !== null;
    }

    private function supportsPostgreSqlGetOrCreate(): bool
    {
        $version = $this->db->pdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (!is_string($version) && !is_int($version) && !is_float($version)) {
            return false;
        }
        $matches = [];
        if (preg_match('/\A(\d+)/', (string) $version, $matches) !== 1) {
            return false;
        }
        return (int) $matches[1] >= 19;
    }
}
