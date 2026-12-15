<?php

declare(strict_types=1);

namespace Kaly\Db;

use Generator;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Explicit owner of nested transaction scopes on one pinned database handle.
 *
 * Depth zero owns BEGIN/COMMIT/ROLLBACK. Nested scopes use LIFO savepoints.
 * This type is opt-in; Database::transactional() keeps its strict top-level contract.
 */
final class TransactionManager
{
    private const int MAX_SAVEPOINT_BYTES = 63;

    /** @var list<string> */
    private array $savepoints = [];
    private bool $transactionOwned = false;
    private ?PDO $pdo = null;
    private bool $poisoned = false;
    private int $nextSavepoint = 1;

    public function __construct(
        private readonly Database $database,
    ) {}

    public function database(): Database
    {
        return $this->database;
    }

    /** Number of open scopes owned by this manager: one outer transaction plus its savepoints. */
    public function depth(): int
    {
        return ($this->transactionOwned ? 1 : 0) + count($this->savepoints);
    }

    /** Open an outer transaction that remains owned across several operations. */
    public function begin(): void
    {
        $this->assertUsable();
        $pdo = $this->database->pdo();
        if ($this->transactionOwned || $pdo->inTransaction()) {
            throw new LogicException('A transaction is already active');
        }
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Could not begin transaction');
        }
        $this->transactionOwned = true;
        $this->pdo = $pdo;
    }

    /** Commit the outer transaction once every nested scope has been closed. */
    public function commit(): void
    {
        $this->assertUsable();
        $this->assertOnlyOuterScope('commit');
        $this->commitOuterTransaction();
    }

    /** Roll back the outer transaction once every nested scope has been closed. */
    public function rollBack(): void
    {
        $this->assertUsable();
        $this->assertOnlyOuterScope('roll back');
        try {
            if (!$this->pdo()->rollBack()) {
                throw new RuntimeException('Could not roll back transaction');
            }
        } catch (Throwable $error) {
            $this->poison();
            throw $error;
        }
        $this->clearOwnedTransaction();
    }

    /** Create a named savepoint as the new innermost scope. */
    public function createSavepoint(string $name): void
    {
        $this->assertUsable();
        self::assertSavepointName($name);
        if (!$this->transactionOwned) {
            throw new LogicException('Cannot create a savepoint outside an owned transaction');
        }
        if ($this->hasOpenSavepoint($name)) {
            throw new LogicException('Savepoint is already open: ' . $name);
        }
        $this->execTransactionSql('SAVEPOINT ' . $this->savepointSqlName($name));
        $this->savepoints[] = $name;
    }

    /**
     * Roll back to the innermost savepoint without releasing it.
     * Rolling back to an older savepoint is rejected so ownership stays a simple LIFO stack.
     */
    public function rollbackToSavepoint(string $name): void
    {
        $this->assertUsable();
        $this->assertCurrentSavepoint($name);
        $this->execTransactionSql('ROLLBACK TO SAVEPOINT ' . $this->savepointSqlName($name));
    }

    /** Release the innermost savepoint after its work or rollback is complete. */
    public function releaseSavepoint(string $name): void
    {
        $this->assertUsable();
        $this->assertCurrentSavepoint($name);
        $this->execTransactionSql('RELEASE SAVEPOINT ' . $this->savepointSqlName($name));
        array_pop($this->savepoints);
    }

    /**
     * Run one operation in an outer transaction or, when already inside an owned
     * transaction, in a generated innermost savepoint scope.
     *
     * @template T
     * @param callable(Database):T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed
    {
        $this->assertUsable();
        $nested = $this->transactionOwned;
        $savepoint = null;
        if (!$nested) {
            $this->begin();
        }
        if ($nested) {
            do {
                $savepoint = 'kaly_sp_' . $this->nextSavepoint++;
            } while ($this->hasOpenSavepoint($savepoint));
            $this->createSavepoint($savepoint);
        }

        try {
            $result = $operation($this->database);
            if ($result instanceof Generator) {
                unset($result);
                throw new LogicException('Consume generators inside the transaction callback');
            }
            if (!$this->pdo()->inTransaction()) {
                throw new LogicException('Callback ended the transaction');
            }
        } catch (Throwable $error) {
            if (!$this->pdo()->inTransaction()) {
                // A direct PDO commit/rollback cannot be prevented, but the physical
                // transaction and every savepoint are gone. Reconcile the owner state
                // instead of misreporting open scopes; the LogicException above remains visible.
                $this->clearOwnedTransaction();
            }
            if ($nested) {
                $this->cleanupFailedNestedScope($savepoint);
                throw $error;
            }
            $this->cleanupFailedOuterScope();
            throw $error;
        }

        if ($nested) {
            try {
                if (!$this->isCurrentSavepoint((string) $savepoint)) {
                    throw new LogicException('Callback left nested transaction scopes open');
                }
                $this->executeTransactionSql('RELEASE SAVEPOINT ' . $this->savepointSqlName((string) $savepoint));
                array_pop($this->savepoints);
            } catch (Throwable $finalizationError) {
                $this->cleanupFailedNestedScope($savepoint);
                throw $finalizationError;
            }
            return $result;
        }
        if ($this->savepoints !== []) {
            $error = new LogicException('Callback left nested transaction scopes open');
            $this->cleanupFailedOuterScope();
            throw $error;
        }
        $this->commitOuterTransaction();
        return $result;
    }

    private function commitOuterTransaction(): void
    {
        try {
            if (!$this->pdo()->commit()) {
                throw new RuntimeException('Could not commit transaction');
            }
        } catch (Throwable $error) {
            $this->reconcileFailedCommit();
            throw $error;
        }
        $this->clearOwnedTransaction();
    }

    private function reconcileFailedCommit(): void
    {
        try {
            if ($this->pdo()->inTransaction() && !$this->pdo()->rollBack()) {
                throw new RuntimeException('Could not roll back transaction after commit failure');
            }
            $this->clearOwnedTransaction();
        } catch (Throwable) {
            $this->poison();
        }
    }

    private function cleanupFailedOuterScope(): void
    {
        try {
            if (!$this->pdo()->inTransaction()) {
                $this->clearOwnedTransaction();
                return;
            }
            if (!$this->pdo()->rollBack()) {
                throw new RuntimeException('Could not roll back transaction');
            }
            $this->clearOwnedTransaction();
        } catch (Throwable) {
            $this->poison();
        }
    }

    private function cleanupFailedNestedScope(?string $savepoint): void
    {
        try {
            if (!$this->pdo()->inTransaction() || $savepoint === null) {
                return;
            }
            $position = array_search($savepoint, $this->savepoints, true);
            if ($position === false) {
                $this->poison();
                return;
            }
            $this->executeTransactionSql('ROLLBACK TO SAVEPOINT ' . $this->savepointSqlName($savepoint));
            $this->executeTransactionSql('RELEASE SAVEPOINT ' . $this->savepointSqlName($savepoint));
            array_splice($this->savepoints, $position);
        } catch (Throwable) {
            $this->poison();
        }
    }

    private function pdo(): PDO
    {
        return $this->pdo ?? $this->database->pdo();
    }

    private function clearOwnedTransaction(): void
    {
        $this->transactionOwned = false;
        $this->savepoints = [];
        $this->pdo = null;
    }

    private function hasOpenSavepoint(string $name): bool
    {
        foreach ($this->savepoints as $openSavepoint) {
            if (strcasecmp($openSavepoint, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function poison(): void
    {
        $this->poisoned = true;
        $this->database->poison();
    }

    private function assertUsable(): void
    {
        if ($this->poisoned) {
            throw new LogicException('Transaction manager is unusable after a failed transaction cleanup');
        }
    }

    private function assertOnlyOuterScope(string $operation): void
    {
        if (!$this->transactionOwned) {
            throw new LogicException('No owned outer transaction to ' . $operation);
        }
        if ($this->savepoints !== []) {
            throw new LogicException('Cannot ' . $operation . ' while nested transaction scopes are open');
        }
    }

    private function assertCurrentSavepoint(string $name): void
    {
        self::assertSavepointName($name);
        if (!$this->isCurrentSavepoint($name)) {
            throw new LogicException('Savepoint is not the innermost owned scope: ' . $name);
        }
    }

    private function isCurrentSavepoint(string $name): bool
    {
        return $this->savepoints !== [] && $this->savepoints[array_key_last($this->savepoints)] === $name;
    }

    private static function assertSavepointName(string $name): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) || strlen($name) > self::MAX_SAVEPOINT_BYTES) {
            throw new LogicException('Invalid savepoint identifier');
        }
    }

    private function execTransactionSql(string $sql): void
    {
        try {
            $this->executeTransactionSql($sql);
        } catch (Throwable $error) {
            $this->poison();
            throw $error;
        }
    }

    private function executeTransactionSql(string $sql): void
    {
        if ($this->pdo()->exec($sql) === false) {
            throw new RuntimeException('Transaction SQL failed: ' . $sql);
        }
    }

    private function savepointSqlName(string $name): string
    {
        $quote = $this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' : '"';
        return $quote . $name . $quote;
    }
}
