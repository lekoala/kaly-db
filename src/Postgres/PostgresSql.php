<?php

declare(strict_types=1);

namespace Kaly\Db\Postgres;

use InvalidArgumentException;
use Kaly\Db\Internal\CrudSql;
use Kaly\Db\Parameter;
use Kaly\Db\SqlFragment;

/** @internal PostgreSQL ON CONFLICT construction; no parsing or connection access. */
final readonly class PostgresSql
{
    public function __construct(
        private CrudSql $crud,
    ) {}

    /**
     * `$key` must be the exact column list of a usable unique index; no schema introspection verifies that here.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     */
    public function insertIfNotExists(string $table, array $key, array $values = []): SqlFragment
    {
        [$insert, $conflictTarget] = $this->conflictInsert($table, $key, $values);
        return new SqlFragment($insert->sql . ' ON CONFLICT (' . $conflictTarget . ') DO NOTHING', $insert->params);
    }

    /**
     * PostgreSQL 19 native atomic insert-or-select.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     */
    public function getOrCreate(string $table, array $key, array $values = []): SqlFragment
    {
        [$insert, $conflictTarget] = $this->conflictInsert($table, $key, $values);
        return new SqlFragment($insert->sql . ' ON CONFLICT (' . $conflictTarget . ') DO SELECT RETURNING *', $insert->params);
    }

    /**
     * `$update` is deliberately explicit: only listed columns present in `$values` are assigned from EXCLUDED.
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @param non-empty-list<string> $update
     */
    public function upsert(string $table, array $key, array $values, array $update): SqlFragment
    {
        [$insert, $conflictTarget] = $this->conflictInsert($table, $key, $values);
        $assignments = $this->updateAssignments($key, $values, $update);
        return new SqlFragment(
            $insert->sql . ' ON CONFLICT (' . $conflictTarget . ') DO UPDATE SET ' . implode(', ', $assignments),
            $insert->params,
        );
    }

    /**
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @return array{0:SqlFragment,1:string}
     */
    private function conflictInsert(string $table, array $key, array $values): array
    {
        // Runtime guards kept: docblock types are not enforced by PHP.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if ($key === []) {
            throw new InvalidArgumentException('PostgreSQL conflict operations require a non-empty key');
        }
        foreach ($key as $value) {
            if ($value === null || $value instanceof Parameter && $value->value === null) {
                throw new InvalidArgumentException('PostgreSQL conflict keys cannot contain null');
            }
            if ($value instanceof SqlFragment) {
                throw new InvalidArgumentException('PostgreSQL conflict keys accept values only, not SQL expressions');
            }
        }
        foreach ($values as $column => $value) {
            if (array_key_exists($column, $key)) {
                throw new InvalidArgumentException('PostgreSQL conflict initialization values cannot overwrite key columns');
            }
        }

        $insert = $this->crud->insert($table, [[
            ...$key,
            ...$values,
        ]]);
        $conflictColumns = [];
        foreach ($key as $column => $value) {
            $conflictColumns[] = $this->crud->column($column);
        }
        return [$insert, implode(', ', $conflictColumns)];
    }

    /**
     * @param non-empty-array<string,mixed> $key
     * @param array<string,mixed> $values
     * @param non-empty-list<string> $update
     * @return non-empty-list<string>
     */
    private function updateAssignments(array $key, array $values, array $update): array
    {
        // Runtime guards kept: docblock types are not enforced by PHP.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if ($update === []) {
            throw new InvalidArgumentException('Upsert requires explicit update columns');
        }
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if (!array_is_list($update)) {
            throw new InvalidArgumentException('Upsert update columns must be a list');
        }

        $seen = [];
        $assignments = [];
        foreach ($update as $column) {
            // @mago-expect analysis:redundant-type-comparison,impossible-condition
            if (!is_string($column)) {
                throw new InvalidArgumentException('Upsert update columns must be strings');
            }
            if (array_key_exists($column, $key)) {
                throw new InvalidArgumentException('Upsert cannot update key columns');
            }
            if (!array_key_exists($column, $values)) {
                throw new InvalidArgumentException('Upsert update columns must be present in values');
            }
            if (array_key_exists($column, $seen)) {
                throw new InvalidArgumentException('Upsert update columns cannot contain duplicates');
            }
            $seen[$column] = true;
            $quoted = $this->crud->column($column);
            $assignments[] = $quoted . ' = EXCLUDED.' . $quoted;
        }
        return $assignments;
    }
}
