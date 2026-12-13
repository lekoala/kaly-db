# Test matrix

The development dependency is the stable Kaly Tests `^0.14` release line, and development tasks are exposed through the Makefile. The matrix below was originally validated with Kaly Tests `dev-main` (commit `eea07da`) on 2026-12-07 using `docker compose -f compose.test.yml run --rm --build php` on Windows 11. The PHP 8.4, PostgreSQL 18 and MySQL 8.4 disposable-engine matrix was rerun with Kaly Tests 0.14.0 through `make test-docker` on 2026-12-13 before the 0.2.0 release. The matrix uses the official PHP CLI images, PostgreSQL 18 and MySQL 8.4 with data in tmpfs. The fixture uses native prepares on PostgreSQL and MySQL.

| Check | Result |
|---|---|
| PHP 8.4.28, SQLite/PostgreSQL/MySQL, with `zend.assertions` 1 and -1 | All cases pass in each of the 6 runs, zero skips |
| PHP 8.5.13, same matrix | All cases pass in each of the 6 runs, zero skips |
| PHP 8.6.0 with PostgreSQL 19.0 (`PHP_VERSION=8.6 POSTGRES_VERSION=19`), same matrix | All cases pass in each of the 6 runs, zero skips |
| Missing PDO driver | Integration cases skipped by default, exit code 1 with `KALY_DB_REQUIRE_DRIVER=1` |
| `examples/blog.php` (PHP 8.5) | Runs, expected output |
| Overhead benchmark (PHP 8.5.13, Linux container, SQLite in-memory, 5 x 10,000 `fetchValue` calls) | PDO median 2.788 µs/call, kaly-db median 3.272 µs/call (~0.5 µs overhead) |
| Large results and PHP 8.5 spike ([note](streaming.md)): PostgreSQL fetch modes, lazy-fetch semantics, SQLite transaction modes, PHP 8.4.28 and 8.5.13, 5 runs per fetch mode | `iterate()` adds 10-60 ns per row over raw PDO; PHP 8.5 streaming bounds memory but truncates an open result silently when the connection runs another query |
| `composer validate --strict` | Valid |
| Mago 1.65.1 `fmt --check`, `lint --minimum-report-level warning`, `analyze` (src, tests, examples, benchmarks) | No issues |
| `tests/types.php` inference fixture | Passes; sensitivity checked by breaking a declared type and removing the negative-case expectation (both reported) |
| GitHub Actions workflow | Passing on `master` (observed 2026-12-08) |

Unit tests exercise pure SQL construction, parameter encoding and PDO test doubles; integration tests are the driver evidence. A single benchmark sample in a container on a desktop host is indicative only. The GitHub Actions workflow runs SQLite on PHP 8.4, 8.5 and 8.6 (Linux and Windows), and the server engines as PHP 8.4 with PostgreSQL 18 plus PHP 8.6 with PostgreSQL 19, each with MySQL 8.4. Server integrations run with assertions both enabled and disabled; the SQLite job also smoke-runs `examples/blog.php`.

This page records which checks were run, where and with what outcome. It deliberately does not count tests: the runner output is the source for counts, and the executable inventory changes with every contract. Re-run the matrix after any change to binding, nulls, transactions, mutations or connection handling, and update the date.
