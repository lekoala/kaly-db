# Queries, connections and results

kaly-db keeps SQL native. These methods remove repeated preparation and binding without translating your query or hiding the PDO escape hatch.

## Query methods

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

## Result semantics

- `fetchOne()` returns the **first** row; it does not check that only one exists.
- `fetchValue()` keeps SQL `NULL` and `false` distinct from "no row".
- `iterate()` surfaces SQL errors at the call site. Consume or discard the generator before running other queries on the same connection.
- `execute()` is for exactly one statement. Trailing statements are driver-dependent: SQLite ignores them, PostgreSQL rejects them. Use `executeScript()` for schema or fixture scripts.
- `executeScript()` passes trusted SQL to the driver through `PDO::exec()`; on MySQL it uses `PDO::query()` and drains driver rowsets because `exec()` would otherwise leave them pending. Script result rows are discarded. Statements run in order and stop at the first error. Do not rely on partial effects after an error: PostgreSQL rolls back a failed simple multi-statement exec as one implicit transaction, while SQLite and MySQL may keep earlier writes. kaly-db does not wrap the script in a transaction; compose it with `transactional()` when the script must be atomic. It takes SQL text, never a file path, and performs no detection: passing a path runs that path as SQL. It must never be built from user input.
- `executeFile($path)` reads a trusted SQL file and runs its contents exactly like `executeScript()`, including inside `transactional()`. The path is used as given (absolute, or relative to the current working directory): there is no base directory, sandbox or allowlist, so only pass developer-controlled paths, never user input. A missing or unreadable file throws `RuntimeException` before any connection is resolved. This is file loading only, not a migration system: ordering, naming and bookkeeping stay in your application.
- Transactions do not make non-transactional statements atomic: MySQL DDL such as `CREATE TABLE` can commit implicitly before a later failure. See the [transaction limitations](transactions.md).
- `lastInsertId()` is driver-specific. On PostgreSQL, prefer `INSERT ... RETURNING id` with `fetchValue()`.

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

## Large results

`iterate()` consumes rows as PHP iteration, but the driver may still buffer the complete result in client memory. PostgreSQL unbuffered reads have an important silent-truncation contract when another query uses the same connection. Read the measured operational guidance in [large results and PHP 8.5](streaming.md) before relying on streaming behavior.
