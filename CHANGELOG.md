# Changelog

All notable changes are documented here. The project follows SemVer; before 1.0, minor releases may contain breaking changes.

## 0.3.0 - 2026-12-15

- `Database::postgres()->explain()` decodes one trusted statement's normal PostgreSQL `EXPLAIN (FORMAT JSON, VERBOSE TRUE)` output through the existing parameter binder without executing it. It does not use `EXPLAIN ANALYZE`, run `ANALYZE`, change planner settings or introduce a plan policy engine.
- `Kaly\Db\Postgres\QueryPlan` exposes the raw decoded JSON, flattened plan nodes, root cost/row estimates and targeted index/sequential-scan helpers, including PostgreSQL conflict arbiter indexes; extraction is independent of PDO column-name casing.
- Optional `parameterFingerprints` observation adds a process-local HMAC identity of the encoded PDO parameter set to `QueryEvent` without exposing parameter values. Named parameter order is canonicalized, positional order and PDO/scalar types remain significant, custom encoders are respected and LOB streams are not consumed by fingerprinting.
- `QueryRecorder`, `QueryCapture`, `QueryReport` and `QueryShapeReport` collect optional query facts: total/read/write/other/failure counts, duration, exact SQL shapes, distinct parameter sets and repeated or identical read executions. Nested captures are inclusive; lifetime worker retention is opt-in; thresholds, exemptions and assertions remain application or test-runner composition concerns. Ordinary introductory SQL comments do not hide read/write classification, without introducing a SQL parser.
- Add explicit opt-in `TransactionManager` nested transaction scopes. The manager owns one pinned handle, composes operations through generated LIFO savepoints inside an owned outer transaction, exposes manual outer/savepoint lifecycle primitives for test harnesses, preserves the strict non-nesting contract of `Database::transactional()` and poisons itself after failed transaction cleanup, leaving connection disposal to the lifecycle owner.
- Document explicit temporal metadata, content comparison, revision and optimistic-locking boundaries in `docs/persistence.md`, with application/agent guidance and a future schema-policy direction. The executable blog schema uses `last_edited_at` instead of a generic update timestamp and no longer creates an automatic author timestamp without a demonstrated requirement.

## 0.2.0 - 2026-12-13

- `Row` decodes one associative PDO row through explicit typed accessors (`int`, `string`, `bool`, finite `float` with underflow detection, exact `decimal`, JSON object/list with out-of-range integers as strings, offset-aware `dateTime`, backed `enum` and nullable variants). It distinguishes missing columns, NULL and invalid representations with column-aware failures, without reflection or automatic hydration. JSON shape diagnostics distinguish valid object/list mismatches from malformed JSON and point to the complementary accessor.
- `Table` is generic over its read row type and accepts an explicit table-level mapper through `Database::table(..., map: ...)`; unmapped tables still return associative PDO rows and writes remain array-based.
- `Table::fetchBy()`, `fetchOneBy()`, `exists()` and `count()` accept either associative equality/`IS NULL` criteria or one trusted positional `SqlFragment` predicate without the `WHERE` keyword. Writes intentionally remain array-only; joins, subqueries, aggregations and complex writes stay native SQL.
- `Sql::and()` and `Sql::or()` compose developer-authored fragments while preserving explicit grouping and positional parameter order. Empty compositions fail; no predicate language, operator tree or query builder is introduced.
- Breaking: `Table::fetchOneBy()` now has native return type `mixed` because a mapper can return any row representation; the precise type is carried by `Table<T>`.
- `Table::fetchAll()` makes whole-table reads explicit, and empty read criteria no longer generate an artificial `WHERE 1 = 1` clause.
- `examples/typed-blog.php` demonstrates the application-owned typed `Tables` catalog pattern with readonly rows, a backed enum and strict row decoding.
- `Table::truncate()` explicitly removes every row using the driver's native operation, with MySQL rejected inside an active transaction to avoid an implicit commit.
- `Database::postgres()->table()` and `Table::postgres()` expose `PostgresTable<T>`, a `Table<T>` specialization for explicit native PostgreSQL capabilities. `PostgresTable::getOrCreate()` atomically inserts or returns an existing row through the table mapper on PostgreSQL 19+, using native `ON CONFLICT DO SELECT RETURNING *` with an explicit unique key/initialization-value split. PostgreSQL 18, SQLite, MySQL and MariaDB fail explicitly rather than using a weaker fallback. `insertIfNotExists()` and `upsert()` use targeted PostgreSQL 9.5+ `ON CONFLICT` clauses: the former reports insertion without reading or mapping, while the latter updates only an explicit non-empty list of initialized non-key columns from `EXCLUDED`.
- Experimental internal SQL-first schema tooling: versioned JSON catalogs and JSON Schema, strict loading, deterministic assembly, schema/prepared fingerprints, direct disposable SQLite/PostgreSQL construction and native catalog inventory.
- `experiments/dx-026` prototypes deterministic generation of application-owned `Tables` methods, readonly row DTOs and `Row`-based mappers from structural SQLite catalog inventory plus explicit PHP representation hints; it is not a supported generator API.
- Executable blog-schema examples and kaly-tests resources for lazy worker rebuilds, SQLite file-copy isolation and PostgreSQL worker databases/template clones.
- Reproducible provisioning and sqldef comparison evidence under `experiments/`; migration engines remain optional and separate from direct construction.
- `Database::executeScript()` runs trusted multi-statement SQL through native `PDO::exec()` without bound parameters. `execute()` keeps its existing behavior and is documented as a one-statement API.
- `Database::executeFile($path)` reads a trusted SQL file and runs its contents exactly like `executeScript()`, failing with `RuntimeException` before connecting when the file is missing or unreadable. `executeScript()` stays SQL-text-only and performs no file-path detection; there is no base-directory sandbox, file registry or migration bookkeeping.
- Runtime hardening after audit: table names validate before connection, malformed insert batches and encoder lists fail with `InvalidArgumentException`, custom encoders can override backed-enum fallback encoding, closed LOB streams are rejected when bound, cursor-close failures no longer mask operation failures, failed rollbacks poison the `Database` instance, and query timings exclude lazy connection resolution.
- `Database::connect()` now rejects an explicit PDO error mode other than `ERRMODE_EXCEPTION` immediately.
- CI runs PostgreSQL/MySQL integrations with assertions enabled and disabled, and smoke-runs `examples/blog.php` in SQLite jobs.
- Development tasks move from Composer scripts to the root `Makefile`; Composer remains responsible for dependency installation and autoloading. The executable test dependency uses the stable `lekoala/kaly-tests` `^0.14` release line instead of `dev-main`.
- No runtime dependency changes.

## 0.1.0

First release.

- `Database`: native SQL with bound parameters (`fetchOne`, `fetchAll`, `fetchValue`, `fetchColumn`, `fetchPairs`, `iterate`, `execute`, `perform`), explicit mapping, `lastInsertId`, top-level `transactional()`, optional query observer.
- `Database::connect()`: connect from a DSN on first use.
- `Table`: simple CRUD with equality/`AND`/`IS NULL` criteria. `update()` and `delete()` reject empty criteria, at runtime and statically (`non-empty-array`).
- `Parameter` (`json`, `lob`, typed scalars), `ParameterEncoder` and opt-in `DateTimeEncoder`.
- `Sql::expr()` for trusted expressions in insert/update values.
- Tested on SQLite with PHP 8.4, 8.5 and 8.6; PostgreSQL 18 with PHP 8.4; PostgreSQL 19 with PHP 8.6; and MySQL 8.4 in both server combinations.
