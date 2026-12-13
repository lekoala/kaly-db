<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

use InvalidArgumentException;
use Kaly\Db\SqlFragment;
use LogicException;

/** @internal Pure SQL construction; no parsing or connection access. */
final readonly class CrudSql
{
    public function __construct(
        private Identifier $identifier,
    ) {}

    public function driver(): string
    {
        return $this->identifier->driver();
    }

    /**
     * @param array<string,mixed>|SqlFragment $where
     * @param array<array-key,mixed> $orderBy Validated here: column => ASC|DESC.
     */
    public function select(string $table, array|SqlFragment $where, array $orderBy, ?int $limit, int $offset): SqlFragment
    {
        if ($limit !== null && $limit < 0 || $offset < 0 || $offset !== 0 && $limit === null) {
            throw new InvalidArgumentException('Invalid limit or offset (offset requires limit)');
        }
        $criteria = $this->where($where);
        $sql = 'SELECT * FROM ' . $this->identifier->table($table) . $criteria['sql'];
        $params = $criteria['params'];
        if ($orderBy !== []) {
            $orders = [];
            foreach ($orderBy as $column => $direction) {
                if (!is_string($column) || !is_string($direction) || !in_array(strtoupper($direction), ['ASC', 'DESC'], true)) {
                    throw new InvalidArgumentException('Expected column => ASC or DESC');
                }
                $orders[] = $this->identifier->column($column) . ' ' . strtoupper($direction);
            }
            $sql .= ' ORDER BY ' . implode(', ', $orders);
        }
        if ($limit !== null) {
            $sql .= ' LIMIT ?';
            $params[] = $limit;
            if ($offset !== 0) {
                $sql .= ' OFFSET ?';
                $params[] = $offset;
            }
        }
        return new SqlFragment($sql, $params);
    }

    /**
     * @param array<string,mixed>|SqlFragment $where
     */
    public function count(string $table, array|SqlFragment $where): SqlFragment
    {
        $criteria = $this->where($where);
        return new SqlFragment('SELECT COUNT(*) FROM ' . $this->identifier->table($table) . $criteria['sql'], $criteria['params']);
    }

    /**
     * @param array<string,mixed>|SqlFragment $where
     */
    public function exists(string $table, array|SqlFragment $where): SqlFragment
    {
        $criteria = $this->where($where);
        return new SqlFragment('SELECT 1 FROM ' . $this->identifier->table($table) . $criteria['sql'] . ' LIMIT 1', $criteria['params']);
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    public function insert(string $table, array $rows): SqlFragment
    {
        // Runtime guard: PHP does not enforce the docblock type.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if (!array_is_list($rows)) {
            throw new InvalidArgumentException('Insert rows must be a list');
        }
        foreach ($rows as $row) {
            // Runtime guard: PHP does not enforce the nested docblock type.
            // @mago-expect analysis:redundant-type-comparison,impossible-condition
            if (!is_array($row)) {
                throw new InvalidArgumentException('Insert rows must be arrays');
            }
        }
        if ($rows === [] || $rows[0] === []) {
            throw new InvalidArgumentException('Insert requires non-empty rows');
        }
        $columns = array_keys($rows[0]);
        $names = [];
        foreach ($columns as $column) {
            $names[] = $this->column($column);
        }
        $groups = [];
        $params = [];
        foreach ($rows as $row) {
            if (count($row) !== count($columns) || array_diff_key($rows[0], $row) !== []) {
                throw new InvalidArgumentException('All insert rows must have the same columns');
            }
            $values = [];
            foreach ($columns as $column) {
                $values[] = $this->value($row[$column], $params);
            }
            $groups[] = '(' . implode(', ', $values) . ')';
        }
        return new SqlFragment(
            'INSERT INTO ' . $this->identifier->table($table) . ' (' . implode(', ', $names) . ') VALUES ' . implode(', ', $groups),
            $params,
        );
    }

    /**
     * @param non-empty-array<string,mixed> $changes
     * @param non-empty-array<string,mixed> $where
     */
    public function update(string $table, array $changes, array $where): SqlFragment
    {
        // Runtime guards kept: docblock types are not enforced by PHP.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if ($changes === []) {
            throw new InvalidArgumentException('Update requires non-empty changes');
        }
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if ($where === []) {
            throw new InvalidArgumentException('Update requires non-empty criteria; use native SQL to update every row');
        }
        $params = [];
        $assignments = [];
        foreach ($changes as $column => $value) {
            $assignments[] = $this->column($column) . ' = ' . $this->value($value, $params);
        }
        $criteria = $this->where($where);
        return new SqlFragment(
            'UPDATE ' . $this->identifier->table($table) . ' SET ' . implode(', ', $assignments) . $criteria['sql'],
            [
                ...$params,
                ...$criteria['params'],
            ],
        );
    }

    /**
     * @param non-empty-array<string,mixed> $where
     */
    public function delete(string $table, array $where): SqlFragment
    {
        // Runtime guard kept: docblock types are not enforced by PHP.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if ($where === []) {
            throw new InvalidArgumentException('Delete requires non-empty criteria; use truncate() to delete every row');
        }
        $criteria = $this->where($where);
        return new SqlFragment('DELETE FROM ' . $this->identifier->table($table) . $criteria['sql'], $criteria['params']);
    }

    /**
     * Whole-table removal is intentionally explicit. SQLite has no TRUNCATE statement;
     * PostgreSQL and MySQL use their native operation without CASCADE or sequence options.
     */
    public function truncate(string $table): SqlFragment
    {
        $name = $this->identifier->table($table);
        $sql = match ($this->identifier->driver()) {
            'sqlite' => 'DELETE FROM ' . $name,
            'pgsql', 'mysql' => 'TRUNCATE TABLE ' . $name,
            default => throw new LogicException('CRUD is not supported for PDO driver: ' . $this->identifier->driver()),
        };
        return new SqlFragment($sql);
    }

    /**
     * @param array<string,mixed>|SqlFragment $where
     * @return array{sql:string,params:list<mixed>}
     */
    private function where(array|SqlFragment $where): array
    {
        if ($where instanceof SqlFragment) {
            $predicate = trim($where->sql);
            if (preg_match('/\Awhere\b/i', $predicate) === 1) {
                throw new InvalidArgumentException('SQL criteria fragments expect a predicate without the WHERE keyword');
            }
            return ['sql' => ' WHERE ' . self::group($predicate), 'params' => $where->params];
        }
        if ($where === []) {
            return ['sql' => '', 'params' => []];
        }
        $parts = [];
        $params = [];
        foreach ($where as $column => $value) {
            $name = $this->column($column);
            if ($value instanceof SqlFragment) {
                throw new InvalidArgumentException(
                    'CRUD array criteria accept equality or null only; pass one SqlFragment as the criteria for expressions',
                );
            }
            if ($value === null) {
                $parts[] = $name . ' IS NULL';
            } else {
                $parts[] = $name . ' = ?';
                $params[] = $value;
            }
        }
        return ['sql' => ' WHERE ' . implode(' AND ', $parts), 'params' => $params];
    }

    private static function group(string $sql): string
    {
        $lineComment = preg_match('/(?:--|#)[^\r\n]*\z/', $sql) === 1;
        return '(' . $sql . ($lineComment ? "\n" : '') . ')';
    }

    public function column(int|string $column): string
    {
        if (!is_string($column)) {
            throw new InvalidArgumentException('Expected a named column');
        }
        return $this->identifier->column($column);
    }

    /**
     * @param list<mixed> $params
     */
    private function value(mixed $value, array &$params): string
    {
        if ($value instanceof SqlFragment) {
            foreach ($value->params as $param) {
                $params[] = $param;
            }
            return self::group($value->sql);
        }
        $params[] = $value;
        return '?';
    }
}
