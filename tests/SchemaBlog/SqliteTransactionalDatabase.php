<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use RuntimeException;

final class SqliteTransactionalDatabase extends SqliteFileDatabase
{
    public function __construct(SqliteBaseline $baseline)
    {
        parent::__construct($baseline);
        if (!$this->pdo()->beginTransaction()) {
            throw new RuntimeException('Cannot begin SQLite test transaction');
        }
    }

    public function release(): void
    {
        try {
            if ($this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
            }
        } finally {
            parent::release();
        }
    }
}
