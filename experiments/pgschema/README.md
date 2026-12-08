# pgschema 1.15.0 investigation evidence

These scripts preserve the PostgreSQL migration investigation without selecting pgschema as the definitive migration engine. They are development evidence only and require a disposable PostgreSQL server configured through `KALY_DB_TEST_DSN`, `KALY_DB_TEST_USER` and `KALY_DB_TEST_PASSWORD`.

```sh
experiments/pgschema/fetch-pgschema.sh
php experiments/pgschema/exclusion-and-extensions.php
```

Verified output on PostgreSQL 18.7:

```text
pgschema version: 1.15.0
apply before extension provisioning: exit 1
apply after extension provisioning:  exit 0
plan after apply:                    exit 0 — No changes detected.
exclusion constraint count:          1
generated search column marker:      's'
```

Interpretation:

- pgschema does not provision `CREATE EXTENSION btree_gist` from the input file, so the first apply fails until the extension is created separately.
- Once the extension exists, the rich schema converges. `No changes detected` is combined here with native catalog checks for the exclusion constraint and generated column.
- The experiment intentionally does not prove rename semantics, deployment safety or complete schema coverage. Those remain open questions before choosing a PostgreSQL migration engine.

The pinned Linux x86_64 binary hash is `51a5315cf8f27ab8bc3379aa29f0a8eed1aa73b8fa7e1f4fb1f1e303bc6481bb`.
