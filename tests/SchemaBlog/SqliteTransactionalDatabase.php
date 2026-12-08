<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use RuntimeException;

final class SqliteTransactionalDatabase extends SqliteFileDatabase
{
    public function __construct(SqliteBaseline $baseline)
    {
        parent::__construct($baseline);
        try {
            if (!$this->pdo()->beginTransaction()) {
                throw new RuntimeException('Cannot begin SQLite test transaction');
            }
        } catch (\Throwable $error) {
            try {
                parent::release();
            } catch (\Throwable $cleanupError) {
                throw new RuntimeException(
                    'SQLite transactional database cleanup failed after acquisition error: ' . $cleanupError->getMessage(),
                    0,
                    $error,
                );
            }
            throw $error;
        }
    }

    public function release(): void
    {
        $rollbackError = null;
        try {
            if ($this->pdo()->inTransaction() && !$this->pdo()->rollBack()) {
                throw new RuntimeException('Cannot roll back SQLite test transaction');
            }
        } catch (\Throwable $error) {
            $rollbackError = $error;
        }

        $releaseError = null;
        try {
            parent::release();
        } catch (\Throwable $error) {
            $releaseError = $error;
        }

        if ($rollbackError !== null && $releaseError !== null) {
            throw new RuntimeException(
                'SQLite transactional cleanup failed; release error after rollback error: ' . $releaseError->getMessage(),
                0,
                $rollbackError,
            );
        }
        if ($rollbackError !== null) {
            throw $rollbackError;
        }
        if ($releaseError !== null) {
            throw $releaseError;
        }
    }
}
