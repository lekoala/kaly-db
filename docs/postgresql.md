# PostgreSQL features

PostgreSQL capabilities whose guarantees cannot be emulated are explicit extensions. They use the same binder, transactions and mappers as the common API, without a driver hierarchy or hidden fallback.

## PostgreSQL tables and conflict operations

PostgreSQL tables are available either for one operation or directly from the connection factory:

```php
$pgUsers = $db->postgres()->table('users'); // PostgresTable<array<string,mixed>>
$user = $pgUsers->getOrCreate(['email' => $email], ['registered_at' => $clock->now()]);
$inserted = $pgUsers->insertIfNotExists(['email' => $email], ['registered_at' => $clock->now()]);
$count = $pgUsers->upsert(
    ['email' => $email],
    ['name' => $name, 'synchronized_at' => $clock->now()],
    ['name', 'synchronized_at'],
);

// Occasional access from a common table view:
$user = $db->table('users')->postgres()->getOrCreate(['email' => $email]);
```

`PostgresTable<T>` extends `Table<T>`: common CRUD keeps the same mapper, connection, transactions and generic row type, while PostgreSQL operations live only on the specialized type. An application catalog for a PostgreSQL schema can therefore return `PostgresTable<T>` directly and centralize the engine choice.

PostgreSQL exposes three targeted conflict operations. All of them use the same validation: `$key` must be non-empty, contain no null or SQL expression, exactly match a usable non-partial unique index or unique constraint, and `$values` cannot overwrite a key column. A missing matching unique index, a conflict limited to another constraint and every other database error fail explicitly. No transaction, retry, schema introspection, fake update or error-message parsing is hidden in any call.

| Method | New row | Existing row | Return |
| --- | --- | --- | --- |
| `insertIfNotExists($key, $values = [])` | Inserts | Does nothing | `bool`: whether a row was inserted |
| `getOrCreate($key, $values = [])` | Inserts | Reads | `T` through the table mapper |
| `upsert($key, $values, $update)` | Inserts | Updates | `int`: affected row count |

`insertIfNotExists()` and `upsert()` require PostgreSQL 9.5 or newer. `insertIfNotExists()` compiles to `INSERT ... ON CONFLICT (...) DO NOTHING` without `RETURNING` or row mapping. `upsert()` compiles to `INSERT ... ON CONFLICT (...) DO UPDATE SET ...` and takes an explicit non-empty list of columns to update from `EXCLUDED`; it never implicitly updates all columns, rejects update columns absent from `$values` and refuses to update key columns. `getOrCreate()` is the one narrow exception to generic upsert staying native SQL: it requires PostgreSQL 19 or newer and compiles to one `INSERT ... ON CONFLICT (...) DO SELECT RETURNING *` statement. An existing row is returned through the table mapper and is never updated.

When the target key and another unique constraint conflict simultaneously, PostgreSQL does not promise which index detects the conflict first: a conflict operation may follow the target path or fail, but never updates or reads a row that does not match the requested key as long as `BEFORE INSERT` triggers leave conflict key values unchanged. The insertion is genuinely attempted even when the key already exists: PostgreSQL sequences may advance and `BEFORE INSERT` triggers may execute. If such a trigger rewrites a conflict key, PostgreSQL uses the rewritten values and kaly-db does not compare them with the requested key. For `getOrCreate()`, PostgreSQL 18, SQLite, MySQL and MariaDB are currently rejected before execution. Their possible fallbacks all weaken the contract without an explicit transaction or additional locking: `DO NOTHING RETURNING` + `SELECT` has an autocommit deletion race, while MySQL/MariaDB error `1062` does not identify which unique constraint failed, ordinary `REPEATABLE READ` reads can use an older snapshot, and parsing error messages or using `INSERT IGNORE`/fake updates is intentionally out of scope.

When conflict examples bind application clock objects, configure `DateTimeEncoder` or pass an already formatted scalar; kaly-db does not implicitly encode `DateTimeInterface`.

## Query plans

`Database::postgres()->explain()` decodes the normal PostgreSQL `EXPLAIN (FORMAT JSON, VERBOSE TRUE)` plan for one trusted statement through the existing parameter binder. It does not execute the statement (`EXPLAIN ANALYZE` is deliberately not used), does not run `ANALYZE`, and does not change planner settings:

```php
$plan = $db->postgres()->explain(
    OrderQueries::CUSTOMER_HISTORY,
    ['customer_id' => 42],
);

$usesSeqScan = $plan->hasSequentialScan('orders');
$usesIndex = $plan->usesIndex('idx_orders_customer_date');
$nodes = $plan->nodes();
$raw = $plan->raw();
```

`QueryPlan` intentionally does not mirror every PostgreSQL node type. It keeps the decoded JSON available through `raw()`, flattens the tree through `nodes()`, and exposes `estimatedRows()`/`totalCost()` for diagnostics. Prefer narrow structural assertions such as the absence of a sequential scan on a large table or the presence of an indispensable index, and pass the real application SQL constant rather than copying a query into the test. Exact costs, row estimates and complete trees are planner/version/data-dependent and make fragile tests. PostgreSQL may include representations of bound values in plan filters, so treat the raw plan as diagnostic input rather than a value-safe log.

## Large results

PHP 8.5 pdo_pgsql streaming and explicit SQL cursors can bound memory, but unbuffered PostgreSQL results are silently truncated if another query uses the same connection. See the measured [large-results guidance](streaming.md).

## Schema tooling

Schema-driven PostgreSQL generation and schema-policy validation are experimental development-tooling directions, not stable runtime features. See the [PostgreSQL schema tooling roadmap](roadmap/postgresql-schema.md).
