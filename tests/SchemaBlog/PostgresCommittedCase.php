<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use Kaly\Db\Database;

/**
 * Per-case committed access to the worker database. Cleanup restores the
 * reference rows so tests may commit their own application transactions.
 */
final class PostgresCommittedCase
{
    public function __construct(
        private readonly PostgresWorkerDatabase $worker,
    ) {}

    public function db(): Database
    {
        return $this->worker->db();
    }

    public function pdo(): \PDO
    {
        return $this->worker->pdo();
    }

    public function release(): void
    {
        PostgresSchemaReset::restore($this->worker->pdo());
    }
}
