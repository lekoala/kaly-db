# Provisioning measurements

`benchmark.php` measures the small blog schema actually used by the kaly-tests resources. It creates only disposable files/databases and implements no persistent inter-run cache.

```sh
php experiments/provisioning/benchmark.php
# or, with PostgreSQL configured:
composer bench:provisioning
```

Evidence captured on 2026-12-08 with PHP 8.4.15, PostgreSQL 18.7 in local disposable Docker and SQLite 3.45.2:

```text
SQLite medians (6fdd4480d93cbe903612a942da40be4f4ab5bf9307fb609d4d5616a9eed970a1)
 - sqlite file rebuild      1.767 ms
 - sqlite memory rebuild    0.520 ms
 - sqlite copy baseline     0.119 ms
PostgreSQL medians (e4d40f6cf773c3802d94b0de89bb801034cf2eeed0ab5b1292cf8c34772b64b9)
 - postgresql create+direct DDL build   63.674 ms
 - postgresql CREATE DATABASE TEMPLATE  39.726 ms
 - postgresql committed reset fixtures  4.372 ms
```

These numbers are local evidence, not a performance guarantee. On this small schema, direct PostgreSQL construction is already cheap enough for a lazy per-worker database; template cloning is cheaper but requires an external per-run template lifecycle. SQLite file copies are cheap enough to make committed-test isolation simple. A persistent cross-run cache should only be reconsidered after the same measurement on a larger application schema.
