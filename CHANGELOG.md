# Changelog

All notable changes are documented here. The project follows SemVer; before 1.0, minor releases may contain breaking changes.

## 0.1.0

First release.

- `Database`: native SQL with bound parameters (`fetchOne`, `fetchAll`, `fetchValue`, `fetchColumn`, `fetchPairs`, `iterate`, `execute`, `perform`), explicit mapping, `lastInsertId`, top-level `transactional()`, optional query observer.
- `Database::connect()`: connect from a DSN on first use.
- `Table`: simple CRUD with equality/`AND`/`IS NULL` criteria. `update()` and `delete()` reject empty criteria, at runtime and statically (`non-empty-array`).
- `Parameter` (`json`, `lob`, typed scalars), `ParameterEncoder` and opt-in `DateTimeEncoder`.
- `Sql::expr()` for trusted expressions in insert/update values.
- Tested on SQLite, PostgreSQL 18 and 19, and MySQL 8.4, with PHP 8.4, 8.5 and 8.6.
