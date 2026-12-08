<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use PDO;
use RuntimeException;

final class PostgresSchemaReset
{
    /**
     * Restores the small reference fixture state for committed-test cases.
     * This helper is intentionally schema-specific; it is not a generic diff or migration engine.
     */
    public static function restore(PDO $pdo): void
    {
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Cannot begin PostgreSQL fixture restore');
        }
        try {
            $pdo->exec('TRUNCATE TABLE posts, authors RESTART IDENTITY CASCADE');
            $pdo->exec(BlogSchema::postgres()->fixturesSql);
            if (!$pdo->commit()) {
                throw new RuntimeException('Cannot commit PostgreSQL fixture restore');
            }
        } catch (\Throwable $error) {
            try {
                if ($pdo->inTransaction() && !$pdo->rollBack()) {
                    throw new RuntimeException('Cannot roll back PostgreSQL fixture restore');
                }
            } catch (\Throwable $rollbackError) {
                throw new RuntimeException(
                    'PostgreSQL fixture restore failed and rollback also failed: ' . $rollbackError->getMessage(),
                    0,
                    $error,
                );
            }
            throw $error;
        }
    }
}
