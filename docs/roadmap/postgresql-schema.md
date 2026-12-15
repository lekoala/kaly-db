# PostgreSQL schema tooling roadmap

**Schema-driven, index-aware PostgreSQL persistence.** This is a roadmap for experimental development tooling in kaly-db, not a runtime dependency or a stabilized public API.

## Separation

```
PostgreSQL native SQL files + catalog.json + native SQL queries
                              | development / CI
                              v
        deterministic assembly + disposable database construction
                              |
                              v
              native catalog inventory + verification
                              |
                              v
                 deterministic PHP generator (later)
                              |
                              v
         generated Tables catalogs, rows, inputs, gateways, enums
                              | production runtime
                              v
                     kaly-db + optional PG encoders
                              |
                              v
                       PDO / PostgreSQL
```

The source of truth is native SQL ordered by a versioned JSON catalog. Building a new disposable database is direct SQL execution and must not depend on a migration engine. sqlite3def, psqldef and pgschema remain optional diff/migration tools for existing databases. Do not reimplement a PostgreSQL parser or schema diff in PHP. Prefer pinned external binaries with checksums, separate from runtime; verify platform support (Windows/WSL, Linux x64 and ARM64). [pglifecycle](https://github.com/gmr/pglifecycle), [pgfmt](https://github.com/gmr/pgfmt), [postgres-lsp](https://github.com/gmr/postgres-lsp), [libpgdump](https://github.com/gmr/libpgdump) and [tree-sitter-postgres](https://github.com/gmr/tree-sitter-postgres) remain possible external tools, but none is the current source format.

## Phase A: prove construction, testing and migration separation

Start with PostgreSQL 18 and an actual application schema written as native SQL. Assemble it deterministically, construct disposable databases directly and test with kaly-tests worker databases or template clones. Compare direct construction with a migrated empty database using native catalog inventories and behavioral constraint checks; an empty diff from psqldef or pgschema is not sufficient evidence.

Test enums, nullable columns, defaults, identities, generated columns, foreign keys, composite unique constraints, partial/expression indexes, range exclusion constraints, extensions, views, functions and grants. Document unsupported objects rather than silently dropping them. Keep the current psqldef generated-column export evidence reproducible and recheck exclusion-constraint idempotency instead of assuming either tool's behavior. psqldef runs must make `legacy_ignore_quotes` explicit; its default mode is part of the reproducible exclusion-churn evidence.

Generated DDL from a diff tool is a proposed transition, not necessarily a safe data migration. Review SQL migrations for renames, backfills, lock durations and expand/contract deploys. CI should prove convergence with the target schema. Test data preservation and rollback/recovery strategy. Pin tool versions and hashes, and keep deployment outside application boot. Measure rebuilds, template clones and fixture resets before introducing any persistent cross-run cache.

## Phase B: conservative code generation

Generate from a verified schema model, initially derived from native PostgreSQL catalogs after direct construction. The JSON catalog supplies ordering, metadata and declared table provenance; `pg_catalog` supplies deployed facts. Keep any external YAML/object-format reader separate from PHP generation if one is ever needed. No runtime YAML parsing or runtime schema introspection in application code. Prefer static PHP files committed to Git, regenerated explicitly (`composer db:generate` / `db:check` are possible future commands). Require deterministic output and stale-file detection. Separate generated persistence rows from domain entities and hand-authored queries. Resolve naming collisions and unsupported types explicitly; no silent fallback to `mixed` for uncertain types.

Initial targets:

- Application-owned `Tables` catalog methods returning `Table<PostRow>` (or the table's own row type) with one declared SQL table name and row mapper per table. The shape is manually validated by `examples/typed-blog.php`; `experiments/dx-026` prototypes the narrow SQLite read-model slice before any PostgreSQL generator contract. Generated methods must support both generated row types and application-owned row classes with custom mappers.
- Row DTOs (readonly, typed fields) and backed enums where the mapping is unambiguous. Generated mappers should call `Row` accessors rather than duplicating conversion utilities.
- Insert shape: distinguish required, optional/defaulted, nullable and generated columns. Absence and explicit null are different. Do not copy DB defaults into PHP unless deliberately chosen.
- Update shapes with optional keys; no implicit changes or dirty tracking.
- CRUD by primary key, including composite keys; return affected count or explicit returned row when supported.
- Lookup methods for eligible unique constraints and B-tree indexes. Generation must not infer application ordering or claim index use without schema evidence. No runtime reflection, relation traversal, lazy loading, identity map or Unit of Work.

Example generated API, not a promised signature:

```php
$posts->fetchById($id);                        // ?PostRow
$posts->fetchByTenantIdAndSlug($tenant, $slug); // ?PostRow if unique
$posts->fetchByAuthorId($authorId, limit: 50);  // list<PostRow>
$posts->updateById($id, ['published_at' => $clock->now()]);
```

The generator can use native SQL with `$db->fetchOne(..., map: PostRow::fromRow(...))` or delegate dynamic assignments to common CRUD. Use explicit projections and deterministic sorting where required, not blind `SELECT *`. For PostgreSQL `RETURNING` and `ON CONFLICT`, generate native SQL or use explicit native extensions such as `PostgresTable::getOrCreate()`, `insertIfNotExists()` and `upsert()`; do not emulate those semantics portably when the engine cannot preserve their guarantees. A generated PostgreSQL catalog may centralize the engine choice by returning `$db->postgres()->table(...)`.

## Index-aware access as a structural contract

Generate only access paths with a defensible index relationship. For v0, restrict to ordinary, valid, non-partial, non-expression B-tree indexes and appropriate equality semantics. Consider leftmost key prefixes; INCLUDE columns are not key columns. Uniqueness applies to the complete unique key, not arbitrary prefixes. Handle nullable unique keys (`NULLS DISTINCT` vs `NULLS NOT DISTINCT`) explicitly, including null lookups. Deduplicate equivalent access paths and method names. Do not infer support from column names alone; collation, operator class, index validity and schema must be considered. A catalog declaration also needs to match the deployed database.

Non-unique results need a deliberate bounded/paginated contract. A deterministic ORDER BY may require an extra sort or an index designed for that access path. Do not generate ORDER BY primary key on every lookup and call it index-covered. Distinguish index-compatible filters, order-compatible scans and index-only scans. None guarantees that the PostgreSQL planner will select an index. Test meaningful plans with representative data and statistics, without blindly asserting every query uses an index scan. `Database::postgres()->explain()` is deliberately only the small inspection primitive for those tests: it is not a plan guard, rule engine or proof that the planner will make the same choice with different data.

Removing the last eligible index should remove its generated method (or fail a declared access check), making affected call sites visible to Mago. Preserve the method if another eligible index still supports it. A CI check must cover both stale code and actual schema convergence. Specialized GIN/GiST, functional and partial indexes need explicit query intent, operator and predicate information; defer until a use case proves the contract. Do not infer semantics from an index name.

## Phase C: native types and richer access

Use explicit PG-specific encoders/decoders for UUIDs, arrays, JSONB, ranges, enums, `numeric` as exact decimal text, civil vs instant time and binary values. `ParameterEncoder` is the current common extension seam; do not add another abstraction until concrete types require it. Generated row mapping is the natural output-decoding location. Verify the actual PDO behavior, not an assumed PostgreSQL type map.

### Values, types and kaly-contracts (decided, not implemented)

- kaly-db encodes a value without knowing the target column type. The generated PostgreSQL layer knows the schema and can enforce type compatibility, nullability and precision.
- An instant (`timestamptz`, `DateTimeInterface` via `DateTimeEncoder`) and a civil value (`date`, `time`, `timestamp without time zone`) are strictly distinct. Never encode one as the other.
- No identical temporal semantics are promised across engines. For example, MySQL `DATETIME`/`TIME` without `(6)` rounds fractional seconds, MySQL `TIMESTAMP` depends on the session time zone, and SQLite stores conventions, not types.
- Encoders are tried in the declared order and the first match wins. Results are never converted implicitly; decoding (e.g. `ParsableCivil*` from kaly-contracts) belongs to generated mapping.
- kaly-db does not depend on kaly-contracts and ships no civil encoder. An application can implement one locally in a few lines (`toString()` to `Parameter::text()`): this supports the current `ParameterEncoder` seam; it is not a reason to add an integration now.
- A `DecimalInterface` remains a possible kaly-contracts candidate, to be explored independently once several real consumers need exact-decimal interoperability. Until then, exact decimals travel as strings.

Explore SQL-file codegen or sqlc-style typed queries only after the basic gateway experiment. PostgreSQL remains the authoritative parser/analyzer. Keep SQL native and user-authored complex queries first class.

## Possible schema policy validation

Keep schema-aware architectural policy checks as a future direction, outside the current implementation slice. Once inventory coverage is representative, `pg_catalog` facts could support opt-in project policies such as disallowed generic timestamp column names with explicit exceptions, timestamp type/timezone requirements, primary-key requirements, foreign-key indexing rules and explicit authorization of automatic timestamp defaults or triggers. This would complement PHP static analysis: the database proves deployed schema facts, while PHP rules cannot know the actual schema. It must remain consumer-configured validation with documented coverage and exceptions, not a runtime schema API, migration engine or mandatory linter. See [explicit temporal metadata and change tracking](../persistence.md) for the modeling guidance such a policy would enforce.

## Non-goals

No mandatory PostgreSQL dependency for kaly-db; no YAML runtime, portable schema API, ORM, query language, custom migration diff engine, or promise that every index-backed method is fast. Schema construction and verification stay development tooling unless real consumer evidence justifies a small public API. The PostgreSQL tooling may eventually split its development dependencies from optional runtime helpers if real deployment needs justify it.
