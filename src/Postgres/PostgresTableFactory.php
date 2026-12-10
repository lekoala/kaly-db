<?php

declare(strict_types=1);

namespace Kaly\Db\Postgres;

use Kaly\Db\Database;

/** Creates PostgreSQL table views without resolving the connection. */
final readonly class PostgresTableFactory
{
    public function __construct(
        private Database $db,
    ) {}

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
