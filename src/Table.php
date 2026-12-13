<?php

declare(strict_types=1);

namespace Kaly\Db;

use Closure;
use Kaly\Db\Internal\Identifier;
use Kaly\Db\Postgres\PostgresTable;
use LogicException;
use UnexpectedValueException;

/**
 * Simple CRUD on a named table. Reads accept AND-combined equality/IS NULL arrays
 * or one explicit SQL predicate fragment; writes stay equality/IS NULL array-only.
 * Not a schema-aware repository or entity. Does not connect until an operation runs.
 * @template T
 */
readonly class Table
{
    /**
     * Null means unmapped associative rows. Reads branch on null because passing the nullable
     * callable directly widens static analyzer inference to array|T.
     * @var (Closure(array<string,mixed>):T)|null
     */
    protected ?Closure $map;

    /**
     * @param (callable(array<string,mixed>):T)|null $map
     */
    public function __construct(
        protected Database $db,
        protected string $name,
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
     * Rows matching equality/IS NULL array criteria or one explicit SQL predicate fragment.
     * Empty array criteria select all rows. Ordering is explicit: without `$orderBy`, the database chooses the order.
     * @param array<string,mixed>|SqlFragment $where A fragment is the predicate without the WHERE keyword
     * @param array<string,string> $orderBy
     * @return list<T>
     */
    public function fetchBy(array|SqlFragment $where = [], array $orderBy = [], ?int $limit = null, int $offset = 0): array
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
     * First row matching equality/IS NULL array criteria or one explicit SQL predicate fragment, or null.
     * Does not prove uniqueness. Ordering is explicit: without `$orderBy`, first is database-defined.
     * A mapper returning null makes a present row indistinguishable from a missing row.
     * @param array<string,mixed>|SqlFragment $where A fragment is the predicate without the WHERE keyword
     * @param array<string,string> $orderBy
     * @return T|null
     */
    public function fetchOneBy(array|SqlFragment $where, array $orderBy = []): mixed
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
     * PostgreSQL-specific operations on this table. Creating this view does not connect;
     * each PostgreSQL operation validates the actual server when it runs.
     * @return PostgresTable<T>
     */
    public function postgres(): PostgresTable
    {
        return new PostgresTable($this->db, $this->name, $this->map);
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
     * Count rows matching equality/IS NULL array criteria or one explicit SQL predicate fragment.
     * Empty array criteria count all rows.
     * @param array<string,mixed>|SqlFragment $where A fragment is the predicate without the WHERE keyword
     */
    public function count(array|SqlFragment $where = []): int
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
     * Whether a row matches equality/IS NULL array criteria or one explicit SQL predicate fragment.
     * Empty array criteria check the whole table.
     * @param array<string,mixed>|SqlFragment $where A fragment is the predicate without the WHERE keyword
     */
    public function exists(array|SqlFragment $where = []): bool
    {
        $query = $this->db->crudSql()->exists($this->name, $where);
        return $this->db->fetchOne($query->sql, $query->params) !== null;
    }
}
