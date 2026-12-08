# Reproducible sqldef evidence

Pinned version: sqldef **3.11.31** (`c6f9f26`), Linux x86_64. `fetch-sqldef.sh` downloads the release archives into `.temp/` and verifies these SHA-256 hashes before extraction:

- `sqlite3def_linux_amd64.tar.gz`: `f39551dda7ff64bcc4052a81871c54922e821198997f46eaf51531a788ada102`
- `psqldef_linux_amd64.tar.gz`: `a07782adec908cfebf2f70bb8651d95d9a8adb526faf69192c7edfedfedb0b05`

The binaries are evidence tools only. They are not Composer dependencies and are not needed for direct database construction.

## Commands

```sh
experiments/sqldef/fetch-sqldef.sh
php experiments/sqldef/sqlite-direct-vs-migrated.php

export KALY_DB_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_test_admin'
export KALY_DB_TEST_USER=postgres
export KALY_DB_TEST_PASSWORD=...
php experiments/sqldef/pgsql-direct-vs-migrated.php
php experiments/sqldef/psqldef-repro.php
```

Use a disposable PostgreSQL server/database. The DSN database name must contain `test` unless the explicit destructive override is set.

## Evidence captured on 2026-12-08

Environment: PHP 8.4.15, PostgreSQL 18.7 in disposable Docker, SQLite 3.45.2, Linux x86_64.

### SQLite direct construction vs sqlite3def migration

`sqlite-direct-vs-migrated.php` produced identical native inventory fingerprints for the blog schema:

```text
schema fingerprint:  98d0d7c76f5b22d3e5087323712e4ab96e2f2e0778486a52c012719b2051b754
prepared fingerprint: 6fdd4480d93cbe903612a942da40be4f4ab5bf9307fb609d4d5616a9eed970a1
direct inventory:    802757a029638716ee92d4331a852f0716e1adfb1c297f900e8b77655bd4301a
migrated inventory:  802757a029638716ee92d4331a852f0716e1adfb1c297f900e8b77655bd4301a
sqlite3def check:    exit 0 — -- Nothing is modified --
inventory differences: 0
```

Invalid statuses and invalid author foreign keys were rejected in both databases.

### PostgreSQL direct construction vs psqldef migration

`pgsql-direct-vs-migrated.php` produced identical native inventory fingerprints for the blog schema:

```text
schema fingerprint:  1d22d0397ef44800537365d19aaaf0babcfdf1767235b0fff281a6606beadb15
prepared fingerprint: e4d40f6cf773c3802d94b0de89bb801034cf2eeed0ab5b1292cf8c34772b64b9
direct inventory:    aa26b7514198886c010aa639daf11b4c61b61e2d9b026893c944a2ad462c273f
migrated inventory:  aa26b7514198886c010aa639daf11b4c61b61e2d9b026893c944a2ad462c273f
psqldef check:       exit 0 — -- Nothing is modified --
inventory differences: 0
```

Generated-search behavior matched and invalid enum values were rejected in both databases.

### psqldef export of generated columns

`psqldef-repro.php` reproduces the export loss with the pinned binary:

```text
psqldef version: 3.11.31 (c6f9f26)
apply exits legacy default: 0/0/0
apply exits legacy_ignore_quotes false: 0/0/0, export exit: 0
exclusion constraint churn (legacy default): reproduced
exclusion constraint churn (legacy_ignore_quotes false): not reproduced
generated column export loss: reproduced
exported documents table:
CREATE TABLE public.documents (
    id bigint NOT NULL GENERATED ALWAYS AS IDENTITY,
    title text NOT NULL,
    search tsvector,
    CONSTRAINT documents_pkey PRIMARY KEY ("id")
);
legacy-default second apply:
-- Apply --
BEGIN;
ALTER TABLE "public"."reservations" DROP CONSTRAINT "reservations_no_overlap";
COMMIT;
third apply:
-- Apply --
BEGIN;
ALTER TABLE "public"."reservations" ADD CONSTRAINT "reservations_no_overlap" EXCLUDE USING gist (room WITH =, visible_during WITH &&) WHERE (status = 'published');
COMMIT;
```

The `search` column is `GENERATED ALWAYS AS (...) STORED` in the desired SQL, but the export contains only `search tsvector`. A psqldef export therefore cannot be treated as a faithful source of truth.

The exclusion constraint flip-flops with psqldef's legacy quote handling left at its default: the second apply drops `reservations_no_overlap`, the third adds it back. Setting `legacy_ignore_quotes: false` avoided the churn in this minimal reproduction. This option must therefore be explicit in every psqldef evaluation, while the default behavior remains upstream bug evidence. Expression exclusions can also make psqldef's generic parser fall back to pgquery with warnings, so constraint idempotency should remain part of any PostgreSQL migration-tool evaluation even when the strict quote mode converges.

`psqldef-repro.sql` is suitable input for upstream bug reports. Do not file reports from this repository without maintainer approval.
