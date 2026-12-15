<?php

declare(strict_types=1);

namespace Kaly\Db\Postgres;

use InvalidArgumentException;
use JsonException;
use Kaly\Db\Database;
use LogicException;
use RuntimeException;

/** PostgreSQL-specific access point. Creating it does not connect or validate the server. */
final readonly class PostgresTableFactory
{
    public function __construct(
        private Database $db,
    ) {}

    /**
     * Decode the normal PostgreSQL JSON plan for one trusted statement.
     *
     * The statement is not executed (`EXPLAIN ANALYZE` is deliberately not used),
     * uses the existing binder for its parameters and runs under the current
     * planner configuration. No statistics or server settings are changed.
     * @param array<array-key,mixed> $params
     */
    public function explain(string $sql, array $params = []): QueryPlan
    {
        if (trim($sql) === '') {
            throw new InvalidArgumentException('Cannot explain an empty SQL statement');
        }
        if ($this->db->crudSql()->driver() !== 'pgsql') {
            throw new LogicException('explain requires a PostgreSQL connection');
        }

        $row = $this->db->fetchOne('EXPLAIN (FORMAT JSON, VERBOSE TRUE) ' . $sql, $params);
        if ($row === null) {
            throw new RuntimeException('PostgreSQL did not return a query plan');
        }
        if (count($row) !== 1) {
            throw new RuntimeException('PostgreSQL returned unexpected query plan output');
        }
        $json = reset($row);
        if (!is_string($json)) {
            throw new RuntimeException('PostgreSQL did not return a JSON query plan');
        }

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('PostgreSQL returned malformed query plan JSON', 0, $error);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('PostgreSQL returned unexpected query plan JSON');
        }

        try {
            return new QueryPlan($decoded);
        } catch (InvalidArgumentException $error) {
            throw new RuntimeException('PostgreSQL returned unexpected query plan JSON', 0, $error);
        }
    }

    /**
     * PostgreSQL-specific table with the common CRUD contract. With `map`, every row
     * read through the table uses that explicit mapper. Construction does not connect.
     * @template T
     * @param (callable(array<string,mixed>):T)|null $map
     * @return ($map is null ? PostgresTable<array<string,mixed>> : PostgresTable<T>)
     */
    public function table(string $name, ?callable $map = null): PostgresTable
    {
        if ($map === null) {
            return new PostgresTable($this->db, $name);
        }
        return new PostgresTable($this->db, $name, $map);
    }
}
