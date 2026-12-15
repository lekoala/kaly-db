# kaly-db documentation

## User guides

- [Queries, connections and results](queries.md) — native SQL methods, result cardinality, lazy iteration, connections and PDO handles.
- [Tables, CRUD and typed catalogs](tables.md) — simple table operations, criteria, safe write contracts, mappers and application-owned catalogs.
- [Values, parameters and row decoding](types.md) — `Parameter`, encoders, dates, JSON, decimals, enums and strict `Row` accessors.
- [Transactions and savepoints](transactions.md) — top-level callbacks, failure semantics, explicit nested scopes and engine differences.
- [Observing queries](observability.md) — `QueryEvent`, `QueryRecorder`, repetition facts and parameter fingerprints.
- [PostgreSQL features](postgresql.md) — PostgreSQL tables, conflict operations, query plans and engine-specific caveats.
- [Explicit temporal metadata and change tracking](persistence.md) — application-owned timestamps, revisions, content comparison, concurrency and audit guidance.

## Design, experiments and validation

- [Design notes](design.md) — architecture, decisions, non-goals and PHP version policy.
- [Experimental schema catalogs](schema.md) — SQL-first catalog assembly, disposable databases and verification.
- [Large results and PHP 8.5 validation](streaming.md) — PDO streaming semantics, measurements and operational risks.
- [Validation and development matrix](validation.md) — task commands, engine matrix, benchmark evidence and compatibility notes.

## Roadmaps

- [PostgreSQL schema tooling roadmap](roadmap/postgresql-schema.md) — experimental schema-driven generation and validation direction, not a stabilized runtime API.
