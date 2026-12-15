# AGENTS.md — kaly-db

## Mission

Build a small, strict PDO companion. Less boilerplate for native SQL and ordinary CRUD, not a new DBAL. It must be useful on its own for SQLite, PostgreSQL and MySQL and independent of Kaly. kaly-db 0.2 additionally explores SQL-first schema catalogs, direct disposable-database construction and native catalog verification as internal development tooling. Migration diff engines remain optional external tools; do not implement one in PHP.

Read `README.md`, `docs/design.md`, `docs/persistence.md`, `docs/schema.md`, `docs/postgresql.md`, and `docs/roadmap/postgresql-schema.md` before proposing changes. The API is 0.x: prove ergonomics and correctness through real consumers before declaring 1.0 stability.

## Documentation policy

The README is the entry point for new users, not an exhaustive reference manual.

- Keep it focused on the library's purpose, installation, representative examples and feature discovery.
- Introduce features briefly and link to dedicated documentation for their detailed contracts.
- Put edge cases, failure semantics, compatibility details and advanced recipes in the relevant documentation guide.
- Keep experimental work, benchmarks, architectural decisions and roadmaps clearly separate from user-facing documentation.
- Maintain `docs/README.md` as the documentation index.
- When adding a feature, update its relevant guide rather than automatically extending the root README.
- Preserve important guarantees when reorganizing documentation; moving content must not silently discard knowledge.

Aim for a README that a new user can read in a few minutes. The documentation should progressively reveal complexity rather than expose all of it at once.

## How to work

1. Start with a concrete use case and its desired calling code. Prefer the shortest explicit API that solves it. Compare against plain PDO.
2. Add or refine a small contract and a focused test, then implement the minimum. Avoid abstractions in anticipation of unrelated features.
3. Run the fastest local loop (`make test-unit`), then actual driver integrations for touched behavior. Do not substitute SQLite for PostgreSQL semantics. Run with `zend.assertions=-1` as well. Keep failing/skipped cases explicit.
4. Measure when claiming a performance improvement. Report command, environment, actual numbers and remaining gaps. Never treat a mock or a generated SQL string as proof of DB behavior.
5. Document public behavior changes and migration impact. Keep code, examples and docs in sync. Do not publish, tag, change external repos or alter dependency contracts without explicit approval.

Prefer familiar PHP control flow and meaningful intermediate names. Keep related decisions, evaluation order and significant side effects visible. Use metrics to prompt review, not to force extraction.

For temporal filters, distinguish civil calendar boundaries from elapsed durations. State the timezone and which bounds are inclusive, derive civil-day start and end independently when local midnight may not exist, and test exact endpoints and relevant timezone transitions.

## Architecture guardrails

- PHP 8.4+, PSR-4 `Kaly\Db\`, strict types, final/readonly where appropriate. No mandatory runtime dependencies other than PDO. Do not require Kaly, PSR-20, Symfony YAML or PostgreSQL binaries.
- Compose around native PDO (including Pdo\Pgsql/Pdo\Sqlite). Keep native handle accessible. No forwarding every PDO method, service locator, auto-reconnect, hidden transaction state or per-query factory resolution.
- `Database` owns execution; CRUD lives only on `Table` (not Active Record). All helpers use the same binder and execution path. Keep implementation helpers `@internal`; do not turn them into extension APIs without evidence.
- SQL and parameter arrays are separate. One calling convention: list or named map, not variadic aliases. No parser or automatic SQL placeholder expansion. Explicit fragments may contain developer-authored SQL only, with bound positional values.
- Bind values explicitly; reject ambiguous types. Object encoding is opt-in or explicitly typed. No implicit JSON, array, object stringification, time or numeric coercion. No application Clock in the database layer.
- Persisted temporal metadata must be explicit: no generic `created_at`/`updated_at`/`deleted_at` by convention, no automatic timestamp or soft-delete behavior without a documented requirement, and no timestamp as a change detector, revision token or optimistic lock. Follow `docs/persistence.md` for semantic names, content comparison, revision and concurrency examples.
- Quote validated identifiers per driver; reject invalid identifiers rather than normalizing. User-selected column/table/sort names must be allowlisted by the application. No raw user SQL. Test injection-shaped values and invalid identifiers.
- Prefer native SQL over abstractions that reproduce SQL syntax. CRUD reads accept associative equality/AND/IS NULL criteria or one explicit SQL predicate fragment, with ordering and bounded reads when needed. Writes remain simple equality/AND/IS NULL. Empty write criteria fail. Small helpers may compose SQL fragments and their bound parameters, but must not introduce a predicate language, operator tree, SQL parser or general-purpose query builder. Do not implement generic joins, relation traversal, magic finders, runtime schema discovery, unit of work or a migration engine. Native SQL remains the escape hatch. Schema-catalog assembly must not parse SQL; native catalog inventory is verification input, not a runtime schema API.
- Transaction callback uses the same pinned handle. Existing transaction is refused, no hidden joins/savepoints or retries. Preserve original failures if rollback fails. Explicitly document lifetime and limitations (DDL, Fiber/concurrent use, cursor lifetime). Do not use assertions for correctness or security.
- PDO output is driver-specific. `fetchOne` means first, `fetchValue` distinguishes missing row from false and NULL. Do not normalize result types globally. Mapping is explicit, ordinary PHP.
- Observation must be optional and must not change the result of an operation. Avoid recording bound values and redact SQL/errors at sinks. No unconditional query logs or prepared statement cache.

## Work plan (not all at once)

**P0 — Validate the runtime (done for 0.1).** Run real driver suites, lint, test assertions disabled. Review exception/cleanup paths and API surface. Static analysis is Mago only (no PHPStan), pinned in `composer.json` and configured like the Kaly framework in `mago.toml`; `make check` must stay clean and `tests/types.php` guards return-type inference. Use the stable Kaly Tests release declared in `composer.json` for executable tests.

**P1 — Consumer trials (two separate experiments).** A small SQLite app or the Kaly blog validates CRUD ergonomics and boilerplate reduction. The kaly-tasks PDO adapter validates transactions, robustness, binding and multi-engine behavior; it may not shrink much code, which is not by itself a failure. Docs are consolidated, not extended, until these trials report. Preserve queue ports and its dynamic resolver/transaction guarantees. Compare calling code and complexity; test against SQLite, MySQL and PostgreSQL. Reconsider duplicate facade methods, encoders and scalar contracts based on actual use. No comparative benchmark gate: the wrapper is a thin layer over PDO and its measured overhead is already recorded. Measure again only if a change adds work on the execution path or a consumer reports a cost.

**P2 — SQL-first schema tooling (current 0.2 experiment).** Versioned `catalog.json` plus the JSON Schema document native SQL ordering, fixtures and application metadata. Loader/validation/assembly/fingerprints stay internal until consumer evidence proves the API. Directly construct disposable SQLite and PostgreSQL databases from the assembled SQL; never require sqlite3def, psqldef or pgschema for this path. Introduce kaly-tests resources without modifying kaly-tests: lazy per-worker rebuilds, SQLite file copies for committed tests, PostgreSQL worker databases/templates and reset strategies matched to the test. Preserve nested-transaction refusal. Compare direct construction with migrated databases using native catalogs plus behavioral constraints; an empty migration-tool diff is insufficient proof. sqlite3def is the preferred SQLite migration candidate. Do not choose psqldef vs pgschema definitively yet; keep their limitations reproducible and pinned. No PHP generator, generic QueryPlanGuard, plugin system, persistent inter-run cache or complete migration CLI in this slice.

**Open questions, answered by P1 evidence only:**

1. Strict scalar/missing-row semantics: comfortable in practice? No second scalar method without a real use case.
2. Dynamic filters: direction decided for reads — explicit `SqlFragment` predicates plus `Sql::and()`/`Sql::or()` composition, with no operator objects or `Where` language. Consider `Sql::in()` only on a demonstrated real case, with a false predicate for empty IN; no placeholder rewriting or implicit array expansion.
3. SQL files: decided — `Database::executeFile()` reads a trusted developer-controlled path as given and delegates to `executeScript()`; `executeScript()` stays SQL-text-only with no path detection. No `Queries` API, base-directory sandbox or migration bookkeeping.
4. Mapping: application or generated static mapping over a runtime hydrator.
5. Lazy entry points: keep both `Closure(): PDO` and `connect()` only if consumers need both. kaly-tasks' current closure may resolve on each statement, unlike the cached factory, so do not substitute blindly; prove transaction-sharing and reservation semantics on all three engines first.
6. `encoders` naming and a possible date shortcut.

Decided, not open: no general guard around `iterate()` (it would forbid valid buffered use, add state and still miss native PDO access); PHP 8.4 stays the minimum (`docs/design.md`).

Do not turn the roadmap into an automatic feature backlog. Widening P2 beyond the first concrete schema/testing experience requires a report and explicit maintainer direction.

## Testing

- `make test-unit` (pure contracts and PDO doubles)
- `make test-schema-blog` (schema catalog construction; PostgreSQL cases skip explicitly without a DSN)
- `make test-schema-postgres` (template plus per-worker PostgreSQL clones; requires disposable PostgreSQL env)
- `make bench-provisioning` (optional rebuild/copy/clone/reset measurements)
- `make test-unit-no-assertions`
- `KALY_DB_REQUIRE_DRIVER=1 make test-suite` (SQLite by default)
- `make test-docker` runs every engine on PHP 8.4 with PostgreSQL 18 (`PHP_VERSION=8.5|8.6`, `POSTGRES_VERSION=19` to override).
- `make check` (Mago format/lint/analyze, unit tests)
- `KALY_DB_TEST_DSN`, `KALY_DB_TEST_USER`, `KALY_DB_TEST_PASSWORD` for other engines. Use disposable DBs; no destructive test reset of a user's schema.
- Revision/optimistic-locking behavior needs real engine integration tests, including frozen-clock no-op/effective-change distinctions and concurrent independent connections; do not prove it with SQLite when PostgreSQL owns the production guarantee.
- `make bench` (optional; real SQLite needed). Never claim a benchmark without running it.
- `PHP_VERSION=8.4|8.5 docker compose -f benchmarks/streaming/compose.yml run --rm --build php` reproduces the large-results and PHP 8.5 spike (`docs/streaming.md`). Measure memory as process RSS, not `memory_get_peak_usage()`.
- CI must fail on a missing expected driver. Include real engine evidence for binding, nulls, transaction and mutation changes.

Before reporting completion, state what changed, what was tested (and on which drivers), what was skipped, what API decisions remain provisional and what actual consumer evidence exists. Prefer a small, reviewed patch over broad speculative implementation.
