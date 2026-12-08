<?php

declare(strict_types=1);

namespace Kaly\Db;

use Kaly\Db\Internal\Identifier;
use LogicException;
use UnexpectedValueException;

/**
 * Simple CRUD on a named table: AND-combined equality and IS NULL criteria.
 * Not a schema-aware repository or entity. Does not connect until an operation runs.
 */
final readonly class Table
{
    public function __construct(
        private Database $db,
        private string $name,
    ) {
        Identifier::validateTableName($name);
    }

    /**
     * @param array<string,mixed> $where
     * @param array<string,string> $orderBy
     * @return list<array<string,mixed>>
     */
    public function fetchBy(array $where = [], array $orderBy = [], ?int $limit = null, int $offset = 0): array
    {
        $query = $this->db->crudSql()->select($this->name, $where, $orderBy, $limit, $offset);
        return $this->db->fetchAll($query->sql, $query->params);
    }

    /**
     * First matching row, or null. Does not prove uniqueness.
     * @param array<string,mixed> $where
     * @param array<string,string> $orderBy
     * @return array<string,mixed>|null
     */
    public function fetchOneBy(array $where, array $orderBy = []): ?array
    {
        $query = $this->db->crudSql()->select($this->name, $where, $orderBy, 1, 0);
        return $this->db->fetchOne($query->sql, $query->params);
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
     * @param array<string,mixed> $where
     */
    public function exists(array $where = []): bool
    {
        $query = $this->db->crudSql()->exists($this->name, $where);
        return $this->db->fetchOne($query->sql, $query->params) !== null;
    }
}
