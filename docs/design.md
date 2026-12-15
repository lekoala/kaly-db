# Design notes

## Goal

PDO already executes native SQL well. kaly-db removes the repetitive prepare/bind/fetch code and covers straightforward CRUD, without putting an ORM or a SQL abstraction between the application and its database.

## Architecture

- `Database`: wraps an existing PDO, resolves a factory on first use, or connects on first use from a DSN (`Database::connect()`). A returned handle is pinned even when validation rejects it; a factory that throws may be retried. One execution path for binding, fetching, mapping, top-level transactions and optional observation.
- `TransactionManager`: an explicit opt-in owner for nested transaction scopes on one pinned handle. It does not replace the strict `Database::transactional()` contract; callers choose it when service composition must work both at top level and inside a caller-owned transaction.
- `Table`: the only common CRUD surface. A named table with no schema knowledge, identity, primary key or connection of its own. It builds SQL internally and executes it through `Database`. Reads accept associative equality criteria or one explicit `SqlFragment` predicate; writes remain array-only. An optional explicit row mapper affects row reads only; writes remain arrays and criteria.
- `Postgres\PostgresTable`: a `Table` specialization for PostgreSQL capabilities whose guarantees cannot be emulated. It keeps the same connection, mapper and transaction context; `Database::postgres()->table()` centralizes the engine choice while `Table::postgres()` remains occasional explicit access. `Database::postgres()->explain()` exposes native JSON query plans without executing their statements. There is no driver hierarchy or automatic fallback.
- `Parameter`, `ParameterEncoder`, `DateTimeEncoder`: explicit input conversion, including JSON bound as text. Driver output is left untouched.
- `Row`: explicit output decoding for one associative PDO row, used by application or generated mappers. Column-aware failures distinguish missing columns, NULL and invalid representations; no reflection or automatic hydration.
- `Sql`, `SqlFragment`: developer-written SQL fragments with bound positional values, accepted in insert/update values and as read predicates. `Sql::and()`/`Sql::or()` only compose grouping and parameter order; they are not a predicate language.
- `Kaly\Db\Internal`: implementation details, outside the compatibility promise.

Composition, not PDO subclassing: driver-specific PDO classes (`Pdo\Pgsql`, `Pdo\Sqlite`) remain reachable through `pdo()`. There is no generic driver interface mirroring PDO.

## Decisions

| Topic | Choice |
|---|---|
| Portability | Same CRUD helpers on SQLite, PostgreSQL, MySQL; your SQL is not translated |
| Fetch mode | Associative rows by default; explicit table-level mapping for typed rows; numeric rows internally for scalars and pairs |
| Missing row | `fetchOne` returns `null`; `fetchValue` throws |
| Cardinality | "First row" is not a uniqueness check; rely on database constraints |
| Binding | One explicit path; no SQL parsing, no automatic array expansion |
| Script files | `executeScript()` takes SQL text only, with no path detection; `executeFile()` reads a trusted developer-controlled path as given (no base directory or sandbox) and delegates to it; missing/unreadable fails before connecting. File loading only, no migration bookkeeping |
| Identifiers | Strict grammar, each part quoted separately; invalid input rejected, never sanitized |
| Criteria | Reads accept either equality/`AND`/`IS NULL` arrays or one trusted `SqlFragment` predicate after `WHERE`; empty array read criteria mean all rows. Writes remain array-only. There is no operator model, SQL parser or dialect translation; `Sql::and()`/`Sql::or()` compose fragments without understanding their contents |
| Writes | Empty values or criteria fail; whole-table deletion is explicit `truncate()`; bulk updates go through native SQL; targeted PostgreSQL conflict operations live on `PostgresTable` rather than being emulated |
| Native extensions | The common API covers contracts that can reasonably be shared; engine-specific capabilities are explicit specialized types, never hidden fallbacks or a generic capability system |
| Transactions | `Database::transactional()` fails fast if one is active; same handle in the callback; no hidden joining, retries or savepoints. `TransactionManager` is the explicit opt-in nested-scope owner and uses a strict LIFO savepoint stack; MySQL `truncate()` is refused inside one because it commits implicitly |
| Lifetime | Returned factory handle resolved once and cached; failed factory resolution may retry; no pooling or reconnection; sequential use |
| Time | Supplied by the application; date encoding is opt-in. `Row::dateTime()` requires explicit offsets bounded to ±15:59 and preserves up to microseconds rather than inventing a timezone or truncating precision. Persisted timestamps need explicit business or operational meaning; time is not a content-change or revision token (see [persistence guidance](persistence.md)) |
| Row decoding | Explicit per-column contract in mappers; nullable accessors accept only SQL NULL, never conversion failure; no global output normalization |
| Observation | Statement execution through `Database` only after connection resolution; one event per `executeScript()`/`executeFile()` script; best effort; no parameter values. Opt-in process-local HMAC parameter fingerprints support equality diagnostics without exposing input; `QueryRecorder` collects inclusive capture facts with opt-in lifetime retention while budgets/assertions stay outside the database layer |
| Dependencies | PHP 8.4+ and PDO only |

`PDO::ATTR_ERRMODE` must be `PDO::ERRMODE_EXCEPTION`. Driver configuration (emulated prepares, encoding, session timezone, foreign keys, timeouts) belongs to the application. Return types, affected-row counts, isolation and error codes are not unified across engines: for example, MySQL may report changed rather than matched rows, so do not infer existence from a no-op update count. Identifier quoting is not an authorization check.

The native PDO handle is an intentional escape hatch; using it directly bypasses observation and binding rules. A callback that ends its own transaction may already have committed before misuse can be detected: this is a caller contract, not a sandbox. If rollback fails while preserving the original exception, the `Database` instance becomes unusable instead of exposing a transactionally suspect handle. Direct use of the native handle can still bypass that guard.

`TransactionManager` keeps ownership comprehensible by refusing transactions it did not open, requiring nested scopes to close in LIFO order, rejecting callbacks that leave extra scopes open and exposing `depth()`. Generated scopes are savepoints inside an owned outer transaction; a successful inner scope never commits the outer transaction. A failed inner scope rolls back to and releases its own savepoint, which is the PostgreSQL recovery path after many SQL errors. Driver-specific quoting keeps keyword-shaped savepoint names valid, names are capped at PostgreSQL's 63-byte identifier limit, generated names skip active manual names and duplicate open names are rejected case-insensitively because engines do not share duplicate-name or truncation semantics. Failed commit finalization rolls back the outer transaction when possible; cleanup failure poisons only the manager; the connection owner must immediately discard the connection, because the manager cannot revoke existing `Database` or PDO references. Engine differences remain explicit: sequences are not rolled back, some DDL commits implicitly (notably on MySQL), other connections do not see uncommitted fixture data, and SQLite lock behavior is not PostgreSQL transaction behavior.

## PHP version

kaly-db requires PHP 8.4. Decided on 2026-12-07; revisit only when a trigger below applies.

- **Not 8.3.** `Database::connect()` uses `PDO::connect()`, which returns the driver subclass (`Pdo\Pgsql`, `Pdo\Sqlite`, `Pdo\Mysql`) with its native methods. On 8.3, that needs a version branch or reflection: the kind of shim kaly-tasks removed when it moved to 8.4. PHP 8.3 only receives security fixes, until 31 December 2027.
- **Not 8.5.** The [PHP 8.5 spike](streaming.md) found no architectural benefit:
  - PostgreSQL driver streaming and SQLite `IMMEDIATE` transactions are PDO settings that the application chooses. They work through the current API on 8.5 and need no kaly-db code.
  - Neither simplifies the library.
  - Requiring 8.5 would exclude PHP 8.4 platforms, such as Debian 13's packaged PHP, for no gain.
- **Support window.** PHP 8.4 receives security fixes until 31 December 2028 ([supported versions](https://www.php.net/supported-versions.php)). CI covers 8.4, 8.5 and 8.6.

Revisit the minimum when PHP 8.4 nears the end of its security support, when kaly-db itself must call something that only a newer PHP provides (not a setting the application can enable), or when its consumers all require a newer version.

## Out of scope

Generic joins, operator trees, relations, magic finders, schema discovery, unit of work, query builder, runtime table registries, generic upserts and migrations. Native SQL remains the answer for anything beyond simple CRUD and explicit native extensions. Application-owned typed `Tables` catalogs are ordinary PHP and may become generated artifacts; they are not an ORM or runtime framework. Schema-driven PostgreSQL tooling is explored separately: see the [PostgreSQL schema tooling roadmap](roadmap/postgresql-schema.md).
