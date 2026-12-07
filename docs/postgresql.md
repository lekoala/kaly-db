# Future package: kaly-db-pgsql

**Schema-driven, index-aware PostgreSQL persistence.** This is a roadmap, not a runtime dependency or an implemented feature of kaly-db.

## Separation

```
PostgreSQL schema YAML (pglifecycle) + native SQL queries
                  | development / CI
                  v
         deterministic PHP generator
                  |
                  v
     generated rows, inputs, gateways, enums
                  | production runtime
                  v
         kaly-db + optional PG encoders
                  |
                  v
              PDO / PostgreSQL
```

Use [pglifecycle](https://github.com/gmr/pglifecycle) for schema import, archive generation and DDL plans; [pgfmt](https://github.com/gmr/pgfmt) and [postgres-lsp](https://github.com/gmr/postgres-lsp) for SQL tooling. [libpgdump](https://github.com/gmr/libpgdump) and [tree-sitter-postgres](https://github.com/gmr/tree-sitter-postgres) may be useful later. Do not reimplement a PostgreSQL parser or schema diff in PHP. Prefer pinned external binaries with checksums, separate from runtime; verify platform support (Windows/WSL, Linux x64 and ARM64). No Rust binary needed for web requests.

## Phase A: prove schema management

Start with PostgreSQL 18 and an actual application schema. Import and build an archive, restore into a clean database, compare it with the original and demand an empty semantic deployment plan. Test enums, nullable columns, defaults, identities, generated columns, foreign keys, composite unique constraints, partial/expression indexes, range exclusion constraints, extensions, views, functions and grants. Document unsupported objects rather than silently dropping them.

YAML describes desired state; generated DDL is a proposed transition, not necessarily a safe data migration. Review SQL migrations for renames, backfills, lock durations and expand/contract deploys. CI should prove convergence with the target schema. Test data preservation and rollback/recovery strategy. Pin the schema format/version and keep deployment outside application boot. Test archive-based database provisioning against existing kaly-tests clone/template workflows; measure before assuming it is faster.

## Phase B: conservative code generation

Generate from a verified version of the pglifecycle format, not a guessed YAML dialect. Keep YAML reading separate from PHP generation: readers produce a minimal schema model (tables, columns, types, keys, indexes) consumed by the generator, so `pg_catalog` could later be an alternative source. Implement only the pglifecycle reader first. No runtime YAML parsing or schema introspection. Prefer static PHP files committed to Git, regenerated explicitly (`composer db:generate` / `db:check` are possible future commands). Require deterministic output and stale-file detection. Separate generated persistence rows from domain entities and hand-authored queries. Resolve naming collisions and unsupported types explicitly; no silent fallback to `mixed` for uncertain types.

Initial targets:

- Row DTOs (readonly, typed fields) and backed enums where the mapping is unambiguous.
- Insert shape: distinguish required, optional/defaulted, nullable and generated columns. Absence and explicit null are different. Do not copy DB defaults into PHP unless deliberately chosen.
- Update shapes with optional keys; no implicit changes or dirty tracking.
- CRUD by primary key, including composite keys; return affected count or explicit returned row when supported.
- Lookup methods for eligible unique constraints and B-tree indexes. No runtime reflection, relation traversal, lazy loading, identity map or Unit of Work.

Example generated API, not a promised signature:

```php
$posts->fetchById($id);                        // ?PostRow
$posts->fetchByTenantIdAndSlug($tenant, $slug); // ?PostRow if unique
$posts->fetchByAuthorId($authorId, limit: 50);  // list<PostRow>
$posts->updateById($id, ['published_at' => $clock->now()]);
```

The generator can use native SQL with `$db->fetchOne(..., map: PostRow::fromRow(...))` or delegate dynamic assignments to common CRUD. Use explicit projections and deterministic sorting where required, not blind `SELECT *`. For PostgreSQL `RETURNING` and `ON CONFLICT`, generate native SQL; do not impose those semantics on the common layer.

## Index-aware access as a structural contract

Generate only access paths with a defensible index relationship. For v0, restrict to ordinary, valid, non-partial, non-expression B-tree indexes and appropriate equality semantics. Consider leftmost key prefixes; INCLUDE columns are not key columns. Uniqueness applies to the complete unique key, not arbitrary prefixes. Handle nullable unique keys (`NULLS DISTINCT` vs `NULLS NOT DISTINCT`) explicitly, including null lookups. Deduplicate equivalent access paths and method names. Do not infer support from column names alone; collation, operator class, index validity and schema must be considered. A YAML declaration also needs to match the deployed database.

Non-unique results need a deliberate bounded/paginated contract. A deterministic ORDER BY may require an extra sort or an index designed for that access path. Do not generate ORDER BY primary key on every lookup and call it index-covered. Distinguish index-compatible filters, order-compatible scans and index-only scans. None guarantees that the PostgreSQL planner will select an index. Test meaningful plans with representative data and statistics, without blindly asserting every query uses an index scan.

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

## Non-goals

No mandatory PostgreSQL dependency for kaly-db; no YAML runtime, portable schema API, ORM, query language, migration engine, or promise that every index-backed method is fast. The PostgreSQL extension may eventually split its development tooling from its optional runtime helpers if real deployment needs justify it.
