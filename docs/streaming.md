# Large results and PHP 8.5: validation note

Spike run on 2026-12-07 to decide whether PHP 8.5 brings a measurable architectural benefit to kaly-db and kaly-tasks. **Decision:** keep PHP 8.4 as the minimum. PHP 8.5 adds two real capabilities, but both are opt-in PDO configuration, require no library code and simplify none. See [PHP version](design.md#php-version).

## Operational guidance

`iterate()` hands rows to PHP one at a time. Whether the complete result is already buffered when the query returns depends on the PDO driver and query. With pdo_pgsql's default buffered mode, a million rows can cost about 150 MiB of process memory while `memory_get_peak_usage()` stays at 2 MiB because PHP's own memory counters do not include the libpq result.

For PostgreSQL large results, **PHP 8.5+** supports `PDO::ATTR_PREFETCH => 0` to fetch rows from the server as you read them, in constant memory. Prefer it per statement on the native handle: `$db->pdo()->prepare($sql, [PDO::ATTR_PREFETCH => 0])`. On PHP 8.4 the setting is silently ignored. On any version, a `DECLARE ... CURSOR` read with `FETCH 1000` inside a transaction keeps memory bounded too.

Independently of result streaming, **SQLite on PHP 8.5+** supports `Pdo\Sqlite::ATTR_TRANSACTION_MODE => Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE`, making `transactional()` take the write lock at `BEGIN`. Concurrent transactions that read before they write then wait for the busy timeout instead of failing with `database is locked`.

**Unbuffered PostgreSQL results can be truncated silently.** While an unbuffered result is open, any other query on the same connection succeeds, but the open result loses its remaining rows: `fetch()` returns `false`, with no exception and no error code. This happens with plain PDO too. In the measured PHP 8.5.13 behavior, once `PREFETCH` was 0 on the connection, a statement option did not turn buffering back on. Run large unbuffered reads on a dedicated connection that does nothing else until the result is consumed or discarded.

## Reproduce

```sh
PHP_VERSION=8.4 docker compose -f benchmarks/streaming/compose.yml run --rm --build php
PHP_VERSION=8.5 docker compose -f benchmarks/streaming/compose.yml run --rm --build php
docker compose -f benchmarks/streaming/compose.yml down
```

Options: `REPEAT=5` (runs per fetch mode), `POSTGRES_VERSION=18`. Scripts in [benchmarks/streaming](../benchmarks/streaming):

- `pg-fetch.php` makes one PostgreSQL fetch measurement per process.
- `pg-semantics.php` checks the lazy-fetch behavior.
- `sqlite-concurrency.php` runs 8 processes × 200 transactions on one WAL file.
- `run.php` runs everything and prints the tables below.

Environment: Windows 11 host, Docker Desktop, official `php:8.4-cli` (8.4.28) and `php:8.5-cli` (8.5.13) images, PostgreSQL 18.7, libsqlite 3.46.1 in both images, PDO native prepares. One desktop host: treat the timings as indicative and the memory and correctness results as the evidence.

## How memory is measured

`memory_get_peak_usage()` only sees the PHP heap. libpq stores a buffered result in its own memory, so the PHP heap stays at 2 MiB in every mode below, including the one holding 149 MiB of rows. The scripts read `/proc/self/status` instead (Linux only):

- **Process peak RSS**: `VmHWM`, the resident memory high-water mark of the whole process, about 28 MiB after startup here.
- **RSS growth**: `VmHWM` at the end minus `VmRSS` after connecting. A value of 0.0 means fetching never exceeded the peak already reached by startup.

`VmHWM` only grows, so each measurement runs in a fresh process.

## PostgreSQL fetch: 1,000,000 rows of ~110 bytes

Median of 5 runs (min-max). Every mode reads the rows as associative arrays.

| PHP | Mode | RSS growth (MiB) | Process peak (MiB) | First row (ms) | Total (ms) |
|---|---|---|---|---|---|
| 8.4 | PDO, buffered (default) | 148.9 | 176.1 | 410 (381-422) | 569 (541-584) |
| 8.4 | kaly-db `iterate()`, buffered | 149.0 | 176.1 | 415 (399-420) | 614 (597-626) |
| 8.4 | PDO, `PREFETCH => 0` on the statement | 148.9 (ignored) | 176.1 | 418 | 577 |
| 8.4 | PDO, `PREFETCH` 0 on the connection | 148.8 (ignored) | 176.0 | 426 | 579 |
| 8.4 | `DECLARE` cursor + `FETCH 1000` in SQL | 0.8 | 28.0 | 54 (53-58) | 788 (759-792) |
| 8.5 | PDO, buffered (default) | 148.4 | 176.3 | 409 (384-427) | 570 (543-586) |
| 8.5 | kaly-db `iterate()`, buffered | 148.5 | 176.5 | 423 (382-432) | 628 (591-642) |
| 8.5 | PDO, `PREFETCH => 0` on the statement | 0.0 | 27.9 | 52 (52-53) | 359 (337-376) |
| 8.5 | PDO, `PREFETCH` 0 on the connection | 0.0 | 28.0 | 52 (51-55) | 360 (348-363) |
| 8.5 | kaly-db `iterate()`, `PREFETCH` 0 on the connection | 0.0 | 27.9 | 53 (51-58) | 391 (381-405) |
| 8.5 | `DECLARE` cursor + `FETCH 1000` in SQL | 0.0 | 28.1 | 54 (51-54) | 764 (740-820) |

- **Driver streaming.** On PHP 8.5, `PDO::ATTR_PREFETCH => 0` makes pdo_pgsql fetch rows from the server as they are read. Peak memory no longer depends on the result size, and the first row arrives about 8 times sooner. It works per statement (`prepare()` options) and per connection (`setAttribute()`).
- **On PHP 8.4,** the same settings are silently ignored. The statement option has no effect, and `setAttribute()` returns `false` without an exception, even with `ERRMODE_EXCEPTION`. `getAttribute(PDO::ATTR_PREFETCH)` throws "driver does not support that attribute" on both versions, so the active mode cannot be read back.
- **Bounded memory without PHP 8.5.** An explicit SQL cursor (`DECLARE ... CURSOR` then `FETCH n` inside a transaction) gives the same memory and first-row latency on any version, at roughly twice the total time with batches of 1000.
- **kaly-db overhead.** `iterate()` adds 10 to 60 ns per row over a raw PDO fetch loop. In the series above: 45 ms per million rows (8.4, buffered), 58 ms (8.5, buffered) and 31 ms (8.5, unbuffered). A second series, rerun with the final scripts while other tests loaded the host, gave 13, 36 and 18 to 57 ms. That is the generator and the cursor bookkeeping. Memory and first-row latency are unchanged in every series.

## PostgreSQL lazy fetch: silent truncation

Each check reads one row of a 100,000-row result, runs `SELECT 42` on the same connection, then reads the rest of the first result.

| Check | PHP 8.4 | PHP 8.5 |
|---|---|---|
| Buffered (default) | 100,000 rows | 100,000 rows |
| `PREFETCH => 0` on the statement | 100,000 (ignored) | **1 row**, `fetch()` returns `false`, `errorInfo` `00000` |
| `PREFETCH` 0 on the connection | 100,000 (ignored) | **1 row**, same |
| Connection 0, statement `PREFETCH => 1` or `100` | 100,000 | **1 row**: a statement option did not opt back into buffering in this measurement |
| Connection set to 0, then back to 100 | 100,000 | 100,000 |
| kaly-db: `iterate()` abandoned after 10 rows, then a query | OK (0.3 ms) | OK (3.4 ms) |
| kaly-db: lazy `iterate()` consumed inside `transactional()` | OK | OK |

- **The other query succeeds.** The unbuffered result loses its remaining rows, with no exception, warning or error code. The same happens with native PDO: a wrapper could not detect it either.
- **Per statement is the safer granularity.** Only the statements that ask for it become unbuffered. A connection-level setting makes every statement lazy, and no statement option restored buffering on that connection in the measured PHP 8.5.13 behavior.
- **Early abandonment is safe.** Destroying the `iterate()` generator closes the cursor, and the next query on the connection works.

## SQLite: concurrent read-then-write transactions

8 processes × 200 transactions, WAL, busy timeout 10 s. Each transaction reads a counter, then writes it.

| Mode | PHP 8.4 | PHP 8.5 |
|---|---|---|
| Default `beginTransaction()` (DEFERRED), read then write | 96 of 1600 committed, 1504 `database is locked` | 33 of 1600 committed, 1567 `database is locked` |
| `exec('BEGIN IMMEDIATE')` (outside `beginTransaction()`) | 1600/1600 | 1600/1600 |
| DEFERRED, write first (the kaly-tasks pattern) | 1600/1600 | 1600/1600 |
| kaly-db `transactional()` with `Pdo\Sqlite::ATTR_TRANSACTION_MODE` IMMEDIATE | not available | 1600/1600 |

The DEFERRED failure count varies between runs (1400 to 1567 of 1600 across four runs on both versions); the other modes never failed. No lost updates in any mode: SQLite fails rather than corrupts.

- **Why DEFERRED fails.** A deferred transaction that reads first cannot wait for the write lock: the busy timeout does not apply to that upgrade, so it fails immediately under contention.
- **IMMEDIATE.** It takes the write lock at `BEGIN` and waits for it normally.
- **PHP 8.5** lets `beginTransaction()`, and therefore `Database::transactional()`, use IMMEDIATE through a connection option, without code. On PHP 8.4, IMMEDIATE requires issuing `BEGIN IMMEDIATE` yourself, outside `transactional()`.
- **kaly-tasks gains nothing.** Its reservation is one `UPDATE … RETURNING`, and its only transaction writes first.

## PHP 8.5 deprecations

Checked by reflection and by running both test suites with `error_reporting=-1`:

- the driver constants on `PDO` (`PDO::MYSQL_ATTR_*`, `PDO::PGSQL_*`, `PDO::SQLITE_*`, replaced by `Pdo\Mysql::*`, `Pdo\Pgsql::*` and `Pdo\Sqlite::*`);
- `Pdo\Pgsql::TRANSACTION_*`;
- the generic `PDO::pgsql*()` aliases (checked at runtime: `pgsqlGetNotify()` on a plain PDO is silent on 8.4.28 and raises `E_DEPRECATED` on 8.5.13).

kaly-db uses none of them. kaly-tasks only reaches `pgsqlGetNotify()` for a plain PDO listener on PHP 8.4 and refuses it on 8.5.

## Tooling

| Check under PHP 8.5.13 | Result |
|---|---|
| kaly-db `composer check`, `composer validate --strict`, integration tests | Clean, no deprecation |
| kaly-tasks PHPStan, Mago lint and format, full PHPUnit suite on three engines | Clean |
| Mago 1.65.1 and PHPStan 2.3.2 on PHP 8.5 syntax (pipe operator, `clone()` with properties, `#[\NoDiscard]`, `array_first()`) | Parsed and analyzed without errors |

## Consequences for kaly-db

- **No code change.** `iterate()` already closes the cursor when the generator is destroyed. Both PHP 8.5 settings work through the existing API.
- **No general guard around `iterate()`.** Refusing other queries while an iterator is open would forbid valid buffered use, add state to `Database` and still not protect native PDO access.
- **Documented instead:** the operational guidance above covers the difference between PHP iteration and driver streaming, the PHP 8.5 settings, the truncation risk, and a dedicated connection for large unbuffered work.
