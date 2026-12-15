<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\TransactionManager;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

final class TransactionManagerPdo extends PDO
{
    public bool $active = false;
    /** @var list<string> */
    public array $scripts = [];
    public bool $failExec = false;
    public bool $failCommit = false;
    public ?string $failNextExec = null;
    public int $errorMode = PDO::ERRMODE_EXCEPTION;

    public function __construct() {}

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_ERRMODE ? $this->errorMode : 'sqlite';
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        if ($attribute === PDO::ATTR_ERRMODE) {
            $this->errorMode = (int) $value;
        }

        return true;
    }

    public function exec(string $statement): int|false
    {
        $this->scripts[] = $statement;
        if ($this->failExec || $this->failNextExec === $statement) {
            $this->failNextExec = null;
            throw new PDOException('transaction SQL failed');
        }
        return 0;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        return $this->active = true;
    }

    public function commit(): bool
    {
        if ($this->failCommit) {
            throw new PDOException('commit failed');
        }
        $this->active = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->active = false;
        return true;
    }
}

return [
    test('manager owns a top-level transaction', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $result = $manager->transactional(static function () use ($manager): int {
            expect($manager->depth())->toBe(1);
            return 8;
        });
        expect($result)->toBe(8);
        expect($manager->depth())->toBe(0);
        expect($pdo->active)->toBe(false);
        expect($pdo->scripts)->toBe([]);
    }),

    test('nested operations use generated LIFO savepoints', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        $manager->transactional(static function () use ($manager): void {
            expect($manager->depth())->toBe(2);
            $manager->transactional(static function () use ($manager): void {
                expect($manager->depth())->toBe(3);
            });
            expect($manager->depth())->toBe(2);
        });
        expect($manager->depth())->toBe(1);
        expect($pdo->scripts)->toBe([
            'SAVEPOINT "kaly_sp_1"',
            'SAVEPOINT "kaly_sp_2"',
            'RELEASE SAVEPOINT "kaly_sp_2"',
            'RELEASE SAVEPOINT "kaly_sp_1"',
        ]);
        $manager->rollBack();
        expect($pdo->active)->toBe(false);
    }),

    test('a failed nested operation rolls back and releases only its savepoint', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        $failure = new DomainException('inner failure');
        try {
            $manager->transactional(static function () use ($failure): void {
                throw $failure;
            });
        } catch (Throwable $actual) {
            expect($actual)->toBe($failure);
        }
        expect($manager->depth())->toBe(1);
        expect($pdo->scripts)->toBe([
            'SAVEPOINT "kaly_sp_1"',
            'ROLLBACK TO SAVEPOINT "kaly_sp_1"',
            'RELEASE SAVEPOINT "kaly_sp_1"',
        ]);
        expect($pdo->active)->toBe(true);
        $manager->rollBack();
    }),

    test('manual savepoints are validated as a LIFO stack', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        expect(static fn() => $manager->createSavepoint('case'))->toThrow(LogicException::class);
        $manager->begin();
        $manager->createSavepoint('outer_case');
        $manager->createSavepoint('inner_case');
        expect(static fn() => $manager->rollbackToSavepoint('outer_case'))->toThrow(LogicException::class);
        expect(static fn() => $manager->releaseSavepoint('outer_case'))->toThrow(LogicException::class);
        $manager->rollbackToSavepoint('inner_case');
        $manager->releaseSavepoint('inner_case');
        $manager->releaseSavepoint('outer_case');
        expect($pdo->scripts)->toBe([
            'SAVEPOINT "outer_case"',
            'SAVEPOINT "inner_case"',
            'ROLLBACK TO SAVEPOINT "inner_case"',
            'RELEASE SAVEPOINT "inner_case"',
            'RELEASE SAVEPOINT "outer_case"',
        ]);
        expect(static fn() => $manager->createSavepoint('bad-name'))->toThrow(LogicException::class);
        $manager->rollBack();
    }),

    test('a failed commit rolls back the outer transaction and leaves the manager usable', static function (): void {
        $pdo = new TransactionManagerPdo();
        $pdo->failCommit = true;
        $manager = new TransactionManager(new Database($pdo));
        expect(static fn() => $manager->transactional(static fn() => null))->toThrow(PDOException::class);
        expect($pdo->active)->toBe(false);
        expect($manager->depth())->toBe(0);

        $pdo->failCommit = false;
        $manager->begin();
        $manager->rollBack();
        expect($pdo->active)->toBe(false);
    }),

    test('outer failure cleanup rolls back even when a manual savepoint is open', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $failure = new DomainException('operation failure');
        try {
            $manager->transactional(static function () use ($manager, $failure): void {
                $manager->createSavepoint('manual_case');
                throw $failure;
            });
        } catch (Throwable $actual) {
            expect($actual)->toBe($failure);
        }
        expect($pdo->active)->toBe(false);
        expect($manager->depth())->toBe(0);
        expect($pdo->scripts)->toBe(['SAVEPOINT "manual_case"']);

        $manager->begin();
        $manager->rollBack();
    }),

    test('a failed nested release is rolled back and cleaned as its own scope', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        $pdo->failNextExec = 'RELEASE SAVEPOINT "kaly_sp_1"';
        expect(static fn() => $manager->transactional(static fn() => null))->toThrow(PDOException::class);
        expect($manager->depth())->toBe(1);
        expect($pdo->scripts)->toBe([
            'SAVEPOINT "kaly_sp_1"',
            'RELEASE SAVEPOINT "kaly_sp_1"',
            'ROLLBACK TO SAVEPOINT "kaly_sp_1"',
            'RELEASE SAVEPOINT "kaly_sp_1"',
        ]);
        $manager->rollBack();
    }),

    test('a callback cannot leave manual savepoints open inside a nested scope', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        expect(static fn() => $manager->transactional(static function () use ($manager): void {
            $manager->createSavepoint('manual_case');
        }))
            ->toThrow(LogicException::class);
        expect($manager->depth())->toBe(1);
        expect($pdo->scripts)->toBe([
            'SAVEPOINT "kaly_sp_1"',
            'SAVEPOINT "manual_case"',
            'ROLLBACK TO SAVEPOINT "kaly_sp_1"',
            'RELEASE SAVEPOINT "kaly_sp_1"',
        ]);
        expect($pdo->active)->toBe(true);
        $manager->rollBack();
    }),

    test('an outer callback cannot return with a manual savepoint open', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        expect(static fn() => $manager->transactional(static function () use ($manager): void {
            $manager->createSavepoint('manual_case');
        }))
            ->toThrow(LogicException::class);
        expect($pdo->active)->toBe(false);
        expect($manager->depth())->toBe(0);
        expect($pdo->scripts)->toBe(['SAVEPOINT "manual_case"']);

        $manager->begin();
        $manager->rollBack();
    }),

    test('generated savepoints skip active manual names', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        $manager->createSavepoint('kaly_sp_1');
        $manager->transactional(static fn() => null);
        expect($pdo->scripts)->toBe([
            'SAVEPOINT "kaly_sp_1"',
            'SAVEPOINT "kaly_sp_2"',
            'RELEASE SAVEPOINT "kaly_sp_2"',
        ]);
        $manager->releaseSavepoint('kaly_sp_1');
        $manager->rollBack();
    }),

    test('portable savepoint identifier length is enforced', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        $longest = str_repeat('a', 63);
        $manager->createSavepoint($longest);
        expect(static fn() => $manager->createSavepoint(str_repeat('b', 64)))->toThrow(LogicException::class);
        $manager->releaseSavepoint($longest);
        $manager->rollBack();
    }),

    test('duplicate open savepoints are rejected and keywords are quoted', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $manager->begin();
        $manager->createSavepoint('order');
        expect(static fn() => $manager->createSavepoint('order'))->toThrow(LogicException::class);
        expect(static fn() => $manager->createSavepoint('ORDER'))->toThrow(LogicException::class);
        expect($pdo->scripts)->toBe(['SAVEPOINT "order"']);
        $manager->releaseSavepoint('order');
        $manager->rollBack();
    }),

    test('a savepoint command failure preserves its error and rolls back the outer transaction', static function (): void {
        $pdo = new TransactionManagerPdo();
        $database = new Database($pdo);
        $manager = new TransactionManager($database);
        expect(static fn() => $manager->transactional(static function () use ($manager, $pdo): void {
            $pdo->failExec = true;
            $manager->createSavepoint('broken_case');
        }))
            ->toThrow(PDOException::class);
        expect($pdo->active)->toBe(false);
        expect($manager->depth())->toBe(0);
        expect($database->pdo())->toBe($pdo);
    }),

    test('a callback error-mode change does not mask its failure or skip rollback', static function (): void {
        $pdo = new TransactionManagerPdo();
        $manager = new TransactionManager(new Database($pdo));
        $failure = new DomainException('operation failure');
        try {
            $manager->transactional(static function () use ($pdo, $failure): void {
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
                throw $failure;
            });
        } catch (Throwable $actual) {
            expect($actual)->toBe($failure);
        }
        expect($pdo->active)->toBe(false);
        expect($manager->depth())->toBe(0);
    }),

    test('a callback cannot swallow a savepoint failure and commit', static function (): void {
        $pdo = new TransactionManagerPdo();
        $database = new Database($pdo);
        $manager = new TransactionManager($database);
        expect(static fn() => $manager->transactional(static function () use ($manager, $pdo): void {
            $pdo->failExec = true;
            try {
                $manager->createSavepoint('broken_case');
            } catch (PDOException) {
                // The manager is already poisoned; swallowing that failure must not commit.
            }
        }))
            ->toThrow(LogicException::class);
        expect($pdo->active)->toBe(false);
        expect($manager->depth())->toBe(0);
        expect($database->pdo())->toBe($pdo);
    }),

    test('an unowned transaction is refused and cleanup failure poisons the manager', static function (): void {
        $pdo = new TransactionManagerPdo();
        $pdo->active = true;
        $manager = new TransactionManager(new Database($pdo));
        expect($manager->begin(...))->toThrow(LogicException::class);

        $pdo = new TransactionManagerPdo();
        $database = new Database($pdo);
        $manager = new TransactionManager($database);
        $manager->begin();
        $pdo->failExec = true;
        expect(static fn() => $manager->createSavepoint('case'))->toThrow(PDOException::class);
        expect(static fn() => $manager->transactional(static fn() => null))->toThrow(LogicException::class);
        expect($database->pdo())->toBe($pdo);
    }),
];
