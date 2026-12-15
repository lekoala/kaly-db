# Transactions and savepoints

Transactions are explicit and tied to one pinned connection. kaly-db does not join, retry or hide transaction ownership.

## Top-level transactions

```php
$db->transactional(function (Database $tx) use ($id): void {
    $tx->table('posts')->update(['views' => 0], ['id' => $id]);
    $tx->execute('INSERT INTO audit (post_id) VALUES (?)', [$id]);
});
```

The transaction commits when the callback returns, and rolls back and rethrows when it throws. If the rollback itself fails, the original exception is preserved and the `Database` instance is poisoned: later operations throw `LogicException` instead of reusing a transactionally suspect handle.

Kept intentionally simple: one top-level transaction at a time. Starting one inside another throws; there are no hidden savepoints or retries. Do not commit or roll back yourself inside the callback, and do not return a generator from it (rejected and rolled back, since it would run after commit). Some engines commit implicitly on DDL.

## Explicit nested transaction scopes

`Database::transactional()` still refuses nesting. When an application service must compose correctly both as a top-level transaction and inside a caller-owned transaction, opt in to that lifecycle explicitly with `TransactionManager`:

```php
use Kaly\Db\TransactionManager;

$transactions = new TransactionManager($db);

$orderId = $transactions->transactional(function (Database $tx) use ($transactions): int {
    // Inside an owned transaction this operation uses a savepoint.
    $transactions->transactional(function (Database $tx): void {
        $tx->execute('UPDATE stock SET reserved = reserved + 1 WHERE product_id = 1');
    });

    return (int) $tx->fetchValue('INSERT INTO orders (status) VALUES (?) RETURNING id', ['pending']);
});
```

The manager owns one pinned connection and a strict LIFO scope stack. At depth zero, `transactional()` uses `BEGIN`/`COMMIT`/`ROLLBACK`; inside an owned transaction it creates and releases a generated savepoint. A nested failure rolls back only that savepoint when the engine supports it, so PostgreSQL can recover from an aborted transaction state without committing the outer scope. A nested success never commits the outer transaction.

Test harnesses and other lifecycle owners can open the outer scope explicitly:

```php
$transactions->begin();
$transactions->createSavepoint('scenario');
// ...
$transactions->rollbackToSavepoint('scenario');
$transactions->releaseSavepoint('scenario');
$transactions->rollBack();
```

Manual savepoints must be released in reverse creation order, and a `transactional()` callback must not leave additional scopes open; the manager rejects and cleans that misuse instead of corrupting its scope stack. Validated names are limited to 63 ASCII bytes (PostgreSQL's identifier limit), quoted for the active driver and duplicate open names are rejected case-insensitively, because savepoint uniqueness, truncation and replacement semantics differ by engine. Generated names skip active manual names instead of failing an otherwise valid nested operation. A failed commit attempts to roll back the outer transaction; the manager remains usable when that recovery leaves a known closed state. This is deliberate scope ownership, not a hidden join: a transaction already opened directly through PDO is refused. Direct PDO use can still bypass the manager; keep transaction control in the manager. DDL implicit commits, sequences, other connections and engine-specific rollback behavior remain outside its portability promise. If transaction cleanup fails, the manager alone is poisoned rather than silently reusing uncertain scope state; the connection owner must immediately discard the connection because services may still hold the `Database`.

A `Database` holds one connection and is meant for sequential use. Use separate instances for concurrent work (Fibers, async).
