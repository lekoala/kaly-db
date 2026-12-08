<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use Kaly\Db\Database;
use RuntimeException;

/**
 * Per-case PostgreSQL transaction over the worker database. It suits tests
 * that do not call Database::transactional() themselves.
 */
final class PostgresTransactionalCase
{
    public function __construct(
        private readonly PostgresWorkerDatabase $worker,
    ) {
        if (!$worker->pdo()->beginTransaction()) {
            throw new RuntimeException('Cannot begin PostgreSQL test transaction');
        }
    }

    public function db(): Database
    {
        return $this->worker->db();
    }

    public function release(): void
    {
        if ($this->worker->pdo()->inTransaction() && !$this->worker->pdo()->rollBack()) {
            throw new RuntimeException('Cannot roll back PostgreSQL test transaction');
        }
    }
}
