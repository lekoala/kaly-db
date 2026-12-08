# Changelog

All notable changes are documented here. The project follows SemVer; before 1.0, minor releases may contain breaking changes.

## Unreleased

- Experimental internal SQL-first schema tooling: versioned JSON catalogs and JSON Schema, strict loading, deterministic assembly, schema/prepared fingerprints, direct disposable SQLite/PostgreSQL construction and native catalog inventory.
- Executable blog-schema examples and kaly-tests resources for lazy worker rebuilds, SQLite file-copy isolation and PostgreSQL worker databases/template clones.
- Reproducible provisioning and sqldef comparison evidence under `experiments/`; migration engines remain optional and separate from direct construction.
- `Database::executeScript()` runs trusted multi-statement SQL through native `PDO::exec()` without bound parameters. `execute()` keeps its existing behavior and is documented as a one-statement API.
- No runtime dependency changes.

## 0.1.0

First release.

- `Database`: native SQL with bound parameters (`fetchOne`, `fetchAll`, `fetchValue`, `fetchColumn`, `fetchPairs`, `iterate`, `execute`, `perform`), explicit mapping, `lastInsertId`, top-level `transactional()`, optional query observer.
- `Database::connect()`: connect from a DSN on first use.
- `Table`: simple CRUD with equality/`AND`/`IS NULL` criteria. `update()` and `delete()` reject empty criteria, at runtime and statically (`non-empty-array`).
- `Parameter` (`json`, `lob`, typed scalars), `ParameterEncoder` and opt-in `DateTimeEncoder`.
- `Sql::expr()` for trusted expressions in insert/update values.
- Tested on SQLite, PostgreSQL 18 and 19, and MySQL 8.4, with PHP 8.4, 8.5 and 8.6.
