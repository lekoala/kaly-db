# kaly-db

**PDO, with less boilerplate.**

A small PHP 8.4+ library around native PDO: one-line queries with bound parameters, simple CRUD on a table, explicit transactions. You keep writing SQL; kaly-db removes the prepare/bind/fetch ceremony around it.

- Native SQL first, no query builder, no ORM, no runtime schema layer.
- Strict and predictable: explicit binding types, no silent conversions, empty write criteria rejected.
- Works with SQLite, PostgreSQL and MySQL, tested against each.
- No dependency beyond `ext-pdo`. Framework-agnostic.

## Installation

```sh
composer require lekoala/kaly-db
```

Requires PHP 8.4+ and the PDO driver for your database.

## Quick start

```php
use Kaly\Db\Database;

$db = Database::connect('sqlite:app.sqlite'); // connects on first use

$posts = $db->table('posts');
$posts->insert(['id' => 1, 'title' => 'Hello', 'views' => 0]);
$post = $posts->fetchOneBy(['id' => 1]);
$recent = $posts->fetchBy(orderBy: ['id' => 'DESC'], limit: 20);

$titles = $db->fetchColumn(
    'SELECT title FROM posts WHERE views >= :minimum ORDER BY views DESC',
    ['minimum' => 1],
);
```

## Querying

Every method takes the SQL and an array of parameters: either a positional list (`?`) or a named map (`:name`, written without the colon in keys). Do not mix the two.

| Method | Returns |
|---|---|
| `fetchOne($sql, $params, map: ...)` | First row (or mapped value), or `null` |
| `fetchAll($sql, $params, map: ...)` | List of rows (or mapped values) |
| `fetchValue($sql, $params)` | First column of the first row; throws `UnderflowException` if there is no row |
| `fetchColumn($sql, $params)` | List of first-column values |
| `fetchPairs($sql, $params)` | Two columns as a key/value map; duplicate keys throw |
| `iterate($sql, $params, map: ...)` | Generator; the query runs immediately, rows are fetched as you consume |
| `execute($sql, $params)` | Affected row count for exactly one statement |
| `executeScript($sql)` | Nothing; runs a trusted multi-statement script without bound parameters |
| `executeFile($path)` | Nothing; reads a trusted SQL file and runs it like `executeScript()` |
| `perform($sql, $params)` | The executed `PDOStatement`, for anything else |
| `transactional($callback)` | The callback's result, after commit |
| `lastInsertId($name)` | PDO's value, unconverted (`string` or `false`) |
| `table($name, map: ...)` | A `Table` for simple CRUD, with optional row mapping |
| `pdo()` | The native PDO handle |

Rows are associative arrays with the values PDO returns; nothing is cast behind your back. To get objects, pass any callable as `map`:

```php
$posts = $db->fetchAll('SELECT id, title FROM posts ORDER BY id', map: PostSummary::fromRow(...));
// list<PostSummary>, as understood by static analysis
```

### Decoding row values

`Row` is the small output-side companion to `Parameter`: construct it inside an explicit mapper and decode columns by contract. It does no reflection or automatic hydration.

```php
use Kaly\Db\Row;

final readonly class PostRow
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public int $id,
        public PostStatus $status,
        public array $metadata,
        public string $rating,
        public ?DateTimeImmutable $publishedAt,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row);
        return new self(
            id: $r->int('id'),
            status: $r->enum('status', PostStatus::class),
            metadata: $r->jsonMap('metadata'),
            rating: $r->decimal('rating'),
            publishedAt: $r->dateTimeOrNull('published_at'),
        );
    }
}
```

The initial surface is `value()` plus `int()`, `string()`, `bool()`, `float()`, `decimal()`, `jsonMap()`, `jsonList()`, `dateTime()` and `enum()`, each typed accessor also having an `OrNull` variant. A missing column, a SQL `NULL` in a non-nullable accessor and an invalid representation are distinct `UnexpectedValueException` diagnostics naming the column. `OrNull` means the column is nullable; it never turns malformed JSON, a bad enum backing value or another conversion error into `null`.

Conversions accept only representations PDO drivers actually use for the requested contract: canonical integer text as well as integers, boolean values or their `0`/`1`/`t`/`f` driver representations, finite numeric floats, exact decimal text, JSON text and backed-enum backing values. Strings and exact decimals are not coerced from arbitrary scalars. Nonzero float text that underflows to zero is rejected rather than silently becoming `0.0`. `decimal()` preserves scale (`"9.50"` stays `"9.50"`) and rejects approximate floats; store exact decimals in native decimal types or text, not in a float column.

`dateTime()` accepts SQL date-time text such as `2026-01-02 03:04:05[.123456]+00:00`, including PostgreSQL's compact numeric offsets and `Z`, with numeric offsets bounded to ±15:59. It requires an explicit offset because a naive `TIMESTAMP`/`DATETIME` has no timezone to invent, and accepts at most six fractional digits because more precision would otherwise be truncated silently. Civil dates and naive times remain application contracts outside this class. `jsonMap()` rejects numeric object keys because PHP arrays cast them to integers and could no longer honor `array<string,mixed>`. JSON integers beyond PHP's integer range decode as strings so their digits are not silently lost. Valid JSON of the wrong object/list shape is distinguished from malformed JSON and the diagnostic points to the complementary accessor.

A few precise semantics worth knowing:

- `fetchOne()` returns the **first** row; it does not check that only one exists.
- `fetchValue()` keeps SQL `NULL` and `false` distinct from "no row".
- `iterate()` surfaces SQL errors at the call site. Consume or discard the generator before running other queries on the same connection.
- `execute()` is for exactly one statement. Trailing statements are driver-dependent: SQLite ignores them, PostgreSQL rejects them. Use `executeScript()` for schema or fixture scripts.
- `executeScript()` passes trusted SQL to the driver through `PDO::exec()`; on MySQL it uses `PDO::query()` and drains driver rowsets because `exec()` would otherwise leave them pending. Script result rows are discarded. Statements run in order and stop at the first error. Do not rely on partial effects after an error: PostgreSQL rolls back a failed simple multi-statement exec as one implicit transaction, while SQLite and MySQL may keep earlier writes. kaly-db does not wrap the script in a transaction; compose it with `transactional()` when the script must be atomic. It takes SQL text, never a file path, and performs no detection: passing a path runs that path as SQL. It must never be built from user input.
- `executeFile($path)` reads a trusted SQL file and runs its contents exactly like `executeScript()`, including inside `transactional()`. The path is used as given (absolute, or relative to the current working directory): there is no base directory, sandbox or allowlist, so only pass developer-controlled paths, never user input. A missing or unreadable file throws `RuntimeException` before any connection is resolved. This is file loading only, not a migration system: ordering, naming and bookkeeping stay in your application.
- `lastInsertId()` is driver-specific. On PostgreSQL, prefer `INSERT ... RETURNING id` with `fetchValue()`.

### Large results

`iterate()` hands rows to PHP one at a time, but by default the driver has already loaded the whole result into client memory when the query returns. PHP's own memory counters do not show it: with pdo_pgsql, a million rows can cost about 150 MiB of process memory while `memory_get_peak_usage()` stays at 2 MiB.

The drivers can stream instead:

- **PostgreSQL, PHP 8.5+:** `PDO::ATTR_PREFETCH => 0` fetches rows from the server as you read them, in constant memory. Prefer it per statement on the native handle: `$db->pdo()->prepare($sql, [PDO::ATTR_PREFETCH => 0])`. On PHP 8.4 the setting is silently ignored. On any version, a `DECLARE ... CURSOR` read with `FETCH 1000` inside a transaction keeps memory bounded too.
- **SQLite, PHP 8.5+:** `Pdo\Sqlite::ATTR_TRANSACTION_MODE => Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE` makes `transactional()` take the write lock at `BEGIN`. Concurrent transactions that read before they write then wait for the busy timeout instead of failing with `database is locked`.

**Unbuffered PostgreSQL results can be truncated silently.** While an unbuffered result is open, any other query on the same connection succeeds, but the open result loses its remaining rows: `fetch()` returns `false`, with no exception and no error code. This happens with plain PDO too. Once `PREFETCH` is 0 on the connection, a statement option cannot turn buffering back on. Run large unbuffered reads on a dedicated connection that does nothing else until the result is consumed or discarded.

Measurements and scripts: [streaming note](docs/streaming.md).

## Simple CRUD

```php
use Kaly\Db\Sql;

$users = $db->table('users');

$users->insert(['id' => 7, 'email' => $email]);
$users->insertMany([$row1, $row2]);
$users->fetchOneBy(['id' => 7]);
$users->fetchAll(orderBy: ['id' => 'ASC']);
$users->fetchBy(['active' => true], orderBy: ['id' => 'ASC'], limit: 50, offset: 100);
$users->update(['email' => $email], ['id' => 7]);
$users->delete(['id' => 7]);
$users->truncate();
$users->exists(['email' => $email]);
$users->count(['active' => true]);

$active = Sql::expr('active = ? AND email LIKE ?', [true, '%@example.test']);
$users->fetchBy($active, orderBy: ['id' => 'ASC'], limit: 50);
$users->count($active);
```

Read criteria are either an associative array or one `SqlFragment`. The array keeps its deliberately small semantics: equality comparisons joined with `AND`, with PHP `null` becoming `IS NULL`. A fragment is the trusted SQL predicate after `WHERE`, with positional parameters; it is developer-written SQL, never user input. Fragments are inserted verbatim, so identifiers inside them need the same validation or allowlisting as native SQL. A leading `WHERE` keyword is a programming error and fails before execution. The same fragment can be reused across `fetchBy()`, `fetchOneBy()`, `exists()` and `count()`. Writes intentionally remain array-only: complex updates and deletes stay native SQL, as do joins, subqueries, aggregations, projections and general upserts.

Empty array read criteria select all rows and generate no artificial `WHERE` clause. `fetchAll()` is the discoverable form of that whole-table read and delegates to the same machinery as `fetchBy([])`. `fetchOneBy()` returns the first matching row or `null`; it does not prove uniqueness. Ordering is always explicit: without `orderBy`, row order is database-defined.

`Sql::and()` and `Sql::or()` compose fragments without becoming a predicate language: they only preserve explicit grouping and positional parameter order. Empty compositions fail rather than silently becoming true or false.

```php
use Kaly\Db\Sql;

$conditions = [Sql::expr('tenant = ?', [$tenant])];
if ($search !== '') {
    $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    $conditions[] = Sql::or(
        Sql::expr("name LIKE ? ESCAPE '!'", [$pattern]),
        Sql::expr("email LIKE ? ESCAPE '!'", [$pattern]),
    );
}

$where = Sql::and(...$conditions);
$total = $users->count($where);
$rows = $users->fetchBy($where, orderBy: ['id' => 'ASC'], limit: 20, offset: 40);
```

Native capabilities that cannot share the same contract are explicit extensions rather than hidden fallbacks. PostgreSQL tables are available either for one operation or directly from the connection factory:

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

When the target key and another unique constraint conflict simultaneously, PostgreSQL does not promise which index detects the conflict first: a conflict operation may follow the target path or fail, but never updates or reads a row that does not match the requested key. The insertion is genuinely attempted even when the key already exists: PostgreSQL sequences may advance and `BEFORE INSERT` triggers may execute. For `getOrCreate()`, PostgreSQL 18, SQLite, MySQL and MariaDB are currently rejected before execution. Their possible fallbacks all weaken the contract without an explicit transaction or additional locking: `DO NOTHING RETURNING` + `SELECT` has an autocommit deletion race, while MySQL/MariaDB error `1062` does not identify which unique constraint failed, ordinary `REPEATABLE READ` reads can use an older snapshot, and parsing error messages or using `INSERT IGNORE`/fake updates is intentionally out of scope.

### PostgreSQL query plans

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

**No accidental whole-table writes.** `update()` and `delete()` require non-empty criteria. They throw at runtime, and their signatures declare `non-empty-array` so static analysis flags a possibly empty `$where` before it ships. To delete every row on purpose, call `truncate()`; to update every row on purpose, use native SQL.

`truncate()` is explicit whole-table removal: SQLite uses `DELETE FROM`, while PostgreSQL and MySQL use `TRUNCATE TABLE` without `CASCADE` or sequence options. Rollback, sequence and trigger consequences remain driver-specific. MySQL refuses the call inside an active transaction because `TRUNCATE` would commit it implicitly; kaly-db never falls back silently to `DELETE`. For an atomic fixture refresh on every transactional engine, wrap ordinary `DELETE` and `executeScript()` in `transactional()`.

`insertMany()` sends one statement, requires the same columns in every row and returns `0` for an empty batch. Mind your driver's placeholder limit on large batches.

For computed values, `Sql::expr()` inserts a trusted SQL fragment with its own positional parameters:

```php
use Kaly\Db\Sql;

$posts->update(['views' => Sql::expr('views + ?', [1])], ['id' => 1]);
```

**Identifiers.** Table and column names must start with a letter or underscore and then use only letters, digits and underscores (`schema.table` allowed). They are quoted for the driver. Invalid names are rejected, never "cleaned". Quoting is not authorization: if a user picks a column or sort order, check it against your own allowlist first. `Sql::expr()` is for developer-written SQL only.

## Typed tables and table catalogs

There are two supported levels of access. Generic, schema-independent access returns native PDO rows:

```php
$rows = $db->table('posts')->fetchBy(); // list<array<string,mixed>>
```

A table can also carry one explicit row mapper. The mapper is any callable with the same semantics as `Database::fetchAll(..., map: ...)`; a static `fromRow()` method is only an application convention:

```php
$posts = $db->table('posts', map: PostRow::fromRow(...)); // Table<PostRow>

$rows = $posts->fetchBy();                    // list<PostRow>
$post = $posts->fetchOneBy(['id' => 42]);      // ?PostRow
```

Mapping affects row reads only. `insert()`, `insertMany()`, `update()`, `delete()` and `truncate()` still take explicit arrays or criteria and never convert objects back into rows. PostgreSQL `getOrCreate()` writes arrays but returns its row through the mapper, while `insertIfNotExists()` and `upsert()` return write outcomes without invoking it. `count()` and `exists()` do not invoke the mapper. Constructing the table still does not connect or map anything. There is no per-query mapper override on `Table`: use native SQL through `Database` for projections and specialized queries. If a mapper itself returns `null`, `fetchOneBy()` cannot distinguish that present row from a missing row; row mappers should normally produce a value.

For an application schema, write a small ordinary PHP catalog yourself. It is not a runtime registry, base class or framework integration:

```php
use Kaly\Db\Database;
use Kaly\Db\Table;

final readonly class Tables
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return Table<PostRow> */
    public function posts(): Table
    {
        return $this->db->table('posts', map: PostRow::fromRow(...));
    }
}

final readonly class PostsRepository
{
    public function __construct(
        private Tables $tables,
    ) {}

    /** @return list<PostRow> */
    public function findPublished(): array
    {
        return $this->tables->posts()->fetchBy(
            ['status' => PostStatus::Published], // backed enums bind their backing value
            ['published_at' => 'DESC'],
        );
    }
}
```

For a PostgreSQL application schema, the same catalog can centralize the engine choice and expose native operations without repeating `postgres()` at every call site:

```php
use Kaly\Db\Postgres\PostgresTable;

final readonly class PostgresTables
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return PostgresTable<TagRow> */
    public function tags(): PostgresTable
    {
        return $this->db->postgres()->table('tags', map: TagRow::fromRow(...));
    }
}

$tag = $tables->tags()->getOrCreate(['name' => $name]);
```

The catalog documents available tables, centralizes SQL names and mappers, propagates generic types to IDEs and static analysis, and is a natural constructor-injected dependency. Ordering and business filtering stay in repositories. Because `Database::transactional()` invokes its callback with the same pinned `Database` instance, a catalog built from that instance remains usable inside the transaction alongside native SQL:

```php
$tables = new Tables($db);

$db->transactional(function (Database $tx) use ($tables, $slug): void {
    $post = $tables->posts()->fetchOneBy(['slug' => $slug]);
    $tx->execute('INSERT INTO audit_log (event) VALUES (?)', ['post.read']);
});
```

The generated-code shape is demonstrated manually in [examples/typed-blog.php](examples/typed-blog.php), including readonly rows, a backed enum, `Row`-based strict mapper decoding and a repository. That file is also the minimal probe for manual Intelephense verification: no consumer-side `@var` annotations are needed to type `$published` or repository results. The catalog is the PHP representation of the schema, not an ORM.

## Parameters

Integers, booleans, `null` and strings are bound with the matching PDO type. Backed enums bind their backing value unless a custom encoder handles them first. Finite floats are bound as text and remain approximate: use strings for exact decimals such as money. Arrays and unknown objects are rejected rather than guessed.

```php
use Kaly\Db\Parameter;

$db->execute('UPDATE settings SET data = ? WHERE id = ?', [Parameter::json($data), 1]);
$db->execute('INSERT INTO files (content) VALUES (?)', [Parameter::lob($stream)]);
```

`Parameter` also offers `text()`, `integer()`, `boolean()` and `null()` when you need to force a type. `Parameter::json(null)` binds the JSON text `null`; use `Parameter::null()` for SQL `NULL`.

### Dates

Date objects are rejected until you choose how they are stored:

```php
use Kaly\Db\DateTimeEncoder;

$db = Database::connect('sqlite:app.sqlite', encoders: [new DateTimeEncoder()]);
```

The default format is UTC with microseconds and offset (`2026-01-02 03:04:05.000000+00:00`). Pass another format or timezone to match your column type. For other value objects, implement `ParameterEncoder`. Encoders are tried in order; the first one that returns a `Parameter` wins. This includes backed enums: a matching encoder overrides the built-in backing-value fallback.

The library never calls `now()`: pass the time from your application clock.

```php
$posts->update(['published_at' => $clock->now()], ['id' => $id, 'published_at' => null]);
```

Persisted timestamps need an explicit meaning and scope. Prefer event or operation names such as `published_at`, `registered_at` or `synchronized_at` over generic timestamps added by convention, and do not use time itself as a content-change detector or optimistic-locking token. See [explicit temporal metadata and change tracking](docs/persistence.md).

## Connections

```php
$db = Database::connect(
    'pgsql:host=localhost;dbname=app',
    'app',
    $password,
    options: [PDO::ATTR_EMULATE_PREPARES => false],
);
```

`connect()` opens the connection on first use, so building the object, or calling `table()`, costs nothing. You can also pass an existing `PDO`, or a `Closure(): PDO` factory. A returned handle is cached; if the factory itself throws, a later use may retry the factory:

```php
$db = new Database($pdo);
$db = new Database(static fn(): PDO => createConfiguredPdo());
```

PDO must use `ERRMODE_EXCEPTION` (the default with `connect()`). `connect()` rejects an explicit option for another error mode immediately instead of waiting for first use. Other driver settings such as native prepares, SQLite foreign keys or session timezone stay yours to configure. There is no automatic reconnection. After handle resolution, cloning a `Database` shares the same pinned PDO handle; cloning before resolution lets each instance resolve its own connection. Use a separate factory/connection for independent work.

## Transactions

```php
$db->transactional(function (Database $tx) use ($id): void {
    $tx->table('posts')->update(['views' => 0], ['id' => $id]);
    $tx->execute('INSERT INTO audit (post_id) VALUES (?)', [$id]);
});
```

Commits when the callback returns, rolls back and rethrows when it throws. If the rollback itself fails, the original exception is preserved and the `Database` instance is poisoned: later operations throw `LogicException` instead of reusing a transactionally suspect handle.

Kept intentionally simple: one top-level transaction at a time. Starting one inside another throws; there are no hidden savepoints or retries. Do not commit or roll back yourself inside the callback, and do not return a generator from it (rejected and rolled back, since it would run after commit). Some engines commit implicitly on DDL.

### Explicit nested transaction scopes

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

## Observing queries

```php
use Kaly\Db\QueryEvent;

$db = Database::connect($dsn, observer: static function (QueryEvent $event): void {
    // $event->sql, $event->durationMs, $event->error
});
```

One event per executed prepared statement. `executeScript()` and `executeFile()` emit one event for the whole script (the file contents, for `executeFile()`) because kaly-db does not split SQL. Durations measure statement/script preparation, binding and execution after the lazy connection has been resolved; connection failures, and `executeFile()` failures to read the file, themselves emit no event. Parameter values are never included. An exception thrown by the observer never changes the query result. SQL text and error messages may still contain sensitive data: redact before logging.

`QueryRecorder` turns those events into facts without applying a test policy:

```php
use Kaly\Db\QueryRecorder;

$recorder = new QueryRecorder();
$db = Database::connect(
    $dsn,
    observer: $recorder->record(...),
    parameterFingerprints: true,
);

$report = $recorder->capture(function () use ($service): void {
    $service->orderSummary(42);
});

$report->queryCount();
$report->readCount();
$report->writeCount();
$report->otherCount();
$report->failedCount();
$report->durationMs();
$report->repeatedReads();  // same read shape with distinct parameter sets
$report->duplicateReads(); // same read shape and same parameter set repeated
```

Parameter fingerprints are opt-in because they derive from bound input. They are HMAC digests of the values actually encoded for PDO, keyed by random process-local material: values are never exposed, and fingerprints are not stable across processes. Named parameters are canonicalized independently of array order, positional parameters keep their order, scalar/PDO types remain distinct and custom encoders are respected. LOB streams are identified by their resource identity without consuming them; the fingerprint cannot compare stream contents. No fingerprint is calculated when the option is disabled, and script events have no parameters.

`capture()` measures one operation; `open()`/`close()` supports HTTP or resource-scoped measurements. Nested captures are inclusive, so a transaction or inner measurement never erases evidence from its parent. The recorder keeps facts only: repetition is a suspicion, not proof of an N+1 bug, and budgets/assertions belong to the caller.

Lifetime worker retention is opt-in because an always-on buffer would grow with every query of a long worker. By default the recorder only feeds active captures. Pass `retainLifetimeEvents: true` to use `report()` for worker facts and `reset()` when that buffer should start over; without that option `report()` fails explicitly instead of producing an empty report that could be misread.

SQL shapes are grouped after `trim()` only. Read/write classification looks at the first keyword after ordinary introductory line or block comments rather than parsing SQL; vendor executable comments are not interpreted. `otherCount()` completes the totals (`queryCount() === readCount() + writeCount() + otherCount()`), and a non-zero value is a signal to inspect `sqlShapes()` when a budget depends on precise read/write counts. A script event remains one `other` event even when its trusted script contains several statements.

Repeated-read facts depend on fingerprint coverage. Compare `fingerprintedQueryCount()` with `queryCount()` before interpreting an empty `repeatedReads()` or `duplicateReads()` result as the absence of a problem; scripts have no parameters and therefore no fingerprints.

Observation is bounded to statements and scripts executed through `Database`. Direct use of `pdo()`, physical connection establishment, transaction control and later cursor consumption are not separate query events. Transaction-control SQL such as `SAVEPOINT` executed through `execute()` is observed as one `other` statement, but calls made directly on the native handle remain invisible. Durations measure the prepare/bind/execute boundary, not necessarily the time needed to consume every row from a cursor.

## Experimental schema catalogs

kaly-db 0.2 also contains internal SQL-first schema tooling: a versioned JSON catalog, deterministic assembly, distinct schema/prepared fingerprints and direct construction of disposable SQLite/PostgreSQL databases. It does not require sqldef, pgschema or any migration engine for new test databases, and it does not change the PDO runtime.

See the [schema catalog guide](docs/schema.md), the executable blog example under `examples/blog-schema`, and the kaly-tests resources under `tests/schema-blog`.

## Development

```sh
make test-unit          # no database needed
make test               # format/lint/analyze plus SQLite in memory, including schema-blog SQLite cases
make test-suite         # test suite only
make test-schema-blog   # schema construction tests; PostgreSQL cases skip without a DSN
make test-schema-postgres  # PostgreSQL template + worker clones, requires disposable env
make check              # Mago format, lint and analysis, then unit tests
make bench-provisioning # optional rebuild/copy/clone/reset measurements

# Every engine (SQLite, PostgreSQL 18, MySQL 8.4) on PHP 8.4
# Override with PHP_VERSION=8.5|8.6 and POSTGRES_VERSION=19
make test-docker
make docker-down  # cleanup if a failed matrix run left services up
```

To run the integration tests against your own disposable database, set `KALY_DB_TEST_DSN`, `KALY_DB_TEST_USER` and `KALY_DB_TEST_PASSWORD`. Each test uses its own connection and a randomly named temporary table. `KALY_DB_REQUIRE_DRIVER=1` turns a missing driver into a failure instead of a skip.

More: [design notes](docs/design.md), [temporal metadata and change tracking](docs/persistence.md), [schema catalogs](docs/schema.md), [test matrix](docs/validation.md), [PostgreSQL roadmap](docs/postgresql.md).

## Versioning

Versions follow SemVer. Until 1.0, a minor release (0.x) may contain breaking changes; they are listed in the [changelog](CHANGELOG.md).

## License

MIT
