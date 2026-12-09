<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

use LogicException;
use PDO;
use RuntimeException;
use Throwable;

use function in_array;
use function is_string;

/**
 * @internal Builds a disposable database directly from the assembled native SQL.
 */
final readonly class SchemaBuilder
{
    /**
     * Executes schema and reference fixtures in one transaction. The caller owns
     * the PDO connection and all driver/session configuration.
     */
    public static function build(PDO $pdo, AssembledSchema $schema): void
    {
        self::execute($pdo, $schema, true);
    }

    /**
     * Executes only structural schema SQL in one transaction. Fixtures remain a
     * separate concern so structural tooling does not depend on fixture validity.
     */
    public static function buildSchema(PDO $pdo, AssembledSchema $schema): void
    {
        self::execute($pdo, $schema, false);
    }

    private static function execute(PDO $pdo, AssembledSchema $schema, bool $withFixtures): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver)) {
            throw new LogicException('PDO did not report a driver name');
        }
        if ($driver !== $schema->driver) {
            throw new LogicException("Catalog driver {$schema->driver} does not match PDO driver $driver");
        }
        if (!in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new LogicException('Direct schema construction currently supports sqlite and pgsql');
        }
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Schema construction requires PDO::ERRMODE_EXCEPTION');
        }
        if ($pdo->inTransaction()) {
            throw new LogicException('Schema construction requires a connection outside a transaction');
        }

        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Could not begin schema construction transaction');
        }
        try {
            $pdo->exec($schema->schemaSql);
            if ($withFixtures && $schema->fixturesSql !== '') {
                $pdo->exec($schema->fixturesSql);
            }
            if (!$pdo->commit()) {
                throw new RuntimeException('Could not commit schema construction');
            }
        } catch (Throwable $error) {
            try {
                if ($pdo->inTransaction() && !$pdo->rollBack()) {
                    throw new RuntimeException('Could not roll back schema construction');
                }
            } catch (Throwable $rollbackError) {
                throw new RuntimeException(
                    'Schema construction failed and rollback also failed: ' . $rollbackError->getMessage(),
                    0,
                    $error,
                );
            }
            throw $error;
        }
    }
}
