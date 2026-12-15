# Experimental schema catalogs

kaly-db 0.2 explores a small SQL-first schema workflow. The runtime stays a strict PDO companion; schema tooling is internal and does not change `Database`, `Table`, transactions or binding. It contains a versioned JSON catalog, deterministic assembly, distinct schema/prepared fingerprints and direct construction of disposable SQLite/PostgreSQL databases. It does not require sqldef, pgschema or any migration engine to build a fresh test database.

The [executable example](../examples/blog-schema) and [kaly-tests resources](../tests/schema-blog) are repository development artifacts, not part of the runtime API.

## Architecture

```text
schema/*.sql + fixtures/*.sql
              |
              v
        catalog.json  ----> resources/catalog.schema.json (editor contract)
              |
              v
 strict loader + deterministic assembler (no SQL parser)
              |
              v
 native SQL document + schema/prepared fingerprints
              |
              v
 direct construction of disposable SQLite/PostgreSQL databases
```

Creating a new disposable database is intentionally separate from migrating an existing database. Direct construction executes the assembled SQL. Migration tools such as sqlite3def, psqldef or pgschema are optional development tools for existing databases; they are not required to build test databases.

## Catalog format

A catalog is versioned JSON, similar in spirit to `composer.json`:

```json
{
  "$schema": "../../../resources/catalog.schema.json",
  "version": 1,
  "driver": "sqlite",
  "sources": [
    "schema/001-authors.sql",
    "schema/002-posts.sql",
    "schema/003-views.sql"
  ],
  "fixtures": ["fixtures/reference.sql"],
  "metadata": {
    "application": "blog-schema-example"
  },
  "tables": {
    "posts": {
      "source": "schema/002-posts.sql",
      "metadata": {
        "owner": "Blog",
        "volume": "large"
      }
    }
  }
}
```

Current rules:

- `version` must be `1`; unknown root and table properties are rejected.
- `driver` is `sqlite`, `pgsql` or `mysql`. Direct construction currently implements SQLite and PostgreSQL.
- `sources` is an ordered array. Exact files are used in order; glob matches are sorted bytewise. A glob that matches nothing is an error.
- `fixtures` is an ordered array of exact files. It represents the reference prepared state, not application migrations.
- Paths are portable relative paths using forward slashes. Absolute paths, wrappers, empty segments, `.` and `..` are rejected.
- Every file is resolved through `realpath`; symlinks escaping the catalog directory are rejected.
- Assembling the same resolved file twice is an error.
- `tables` connects logical table names to source files for validation and application metadata. The assembler does not parse SQL, so this is declared provenance, not proof that the file creates that table.
- Root `metadata` and per-table `metadata` are application-owned extensible objects. The loader validates their shape but does not interpret unknown keys; experiments must document any meaning they assign locally.
- JSON duplicate keys are a known limitation of native `json_decode`: the last value wins. Do not treat the loader as a full JSON Schema or JSON lexer. `resources/catalog.schema.json` is provided for editors and external validators.

The JSON Schema file is a documentation/editor contract. Runtime validation is implemented in PHP and only covers properties consumed by kaly-db, so no Composer dependency is added.

## Fingerprints

Assembly produces two distinct SHA-256 fingerprints:

- `schemaFingerprint`: driver, ordered resolved source paths and SQL bytes.
- `preparedFingerprint`: schema fingerprint plus ordered resolved fixture paths and SQL bytes.

Catalog metadata and formatting of `catalog.json` do not affect fingerprints. Renaming a resolved source file does affect them because ordering and paths are part of the deterministic document. The fingerprint seeds are versioned internally; do not treat fingerprints as a cross-version stable public contract yet.

## Direct construction

`SchemaBuilder` is internal. It verifies the PDO driver, requires `PDO::ERRMODE_EXCEPTION` and refuses an already-open transaction. `build()` executes schema plus fixtures in one transaction; `buildSchema()` executes only structural SQL for tooling such as generation, so fixture validity remains separate:

```php
use Kaly\Db\Schema\CatalogLoader;
use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SqlAssembler;

$schema = SqlAssembler::assemble(CatalogLoader::load('examples/blog-schema/sqlite/catalog.json'));
$pdo = new PDO('sqlite:' . $path);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
SchemaBuilder::build($pdo, $schema);
```

The caller owns connection/session configuration. For SQLite this includes foreign keys, journal mode and other PRAGMAs. For PostgreSQL it includes database creation, roles, extensions that must preexist and search path policy.

## kaly-tests resources

The blog example under `tests/schema-blog` demonstrates the intended first testing experience without modifying kaly-tests. Its temporal columns are deliberate examples rather than convention: `published_at` is the publication event and `last_edited_at` is the last editorial content change; authors carry no automatic creation timestamp because the example has no requirement for one.

- one lazily constructed SQLite baseline per worker;
- one file copy per test, so committed writes are visible through a second connection and cleanup can discard the file;
- a PostgreSQL database per worker, either rebuilt lazily from native SQL or cloned with `CREATE DATABASE ... TEMPLATE` when `KALY_DB_TEST_PG_TEMPLATE` is set;
- per-test PostgreSQL transaction or committed access with explicit fixture restoration;
- unchanged refusal of nested `Database::transactional()` calls.

Run:

```sh
make test-schema-blog

# PostgreSQL template + per-worker clones, requires a disposable PostgreSQL database:
export KALY_DB_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=kaly_test_admin'
export KALY_DB_TEST_USER=postgres
export KALY_DB_TEST_PASSWORD=...
make test-schema-postgres
```

The database name in `KALY_DB_TEST_DSN` must contain `test` unless `KALY_DB_TEST_ALLOW_DESTRUCTIVE=1` is set. Use a disposable server or database. No persistent inter-run cache is implemented; `make bench-provisioning` measures whether one would be justified on a representative schema.

## Independent verification

`SchemaInventory` reads native PostgreSQL and SQLite catalogs. It captures tables, columns, defaults, identity/generated markers, constraints, indexes, views and PostgreSQL enum labels. Coverage is intentionally incomplete in this slice: extensions, sequences, triggers, functions, policies and other objects are not yet modeled. It is experimental verification input for direct-vs-migrated comparison and later code generation input; it is not a SQL parser or portable schema abstraction. The first generated artifact under evaluation is the application-owned `Tables` catalog shape validated manually in `examples/typed-blog.php` and prototyped in `experiments/dx-026`, before richer rows, input shapes or index-backed methods.

An inventory fingerprint only compares the covered objects. It is not exhaustive proof that two schemas are equivalent. A successful migration-tool diff is not sufficient proof either. The comparison scripts also check native inventories and behavior of important constraints:

```sh
experiments/sqldef/fetch-sqldef.sh
php experiments/sqldef/sqlite-direct-vs-migrated.php
php experiments/sqldef/pgsql-direct-vs-migrated.php   # needs KALY_DB_TEST_DSN
php experiments/sqldef/psqldef-repro.php              # psqldef upstream evidence
experiments/pgschema/fetch-pgschema.sh
php experiments/pgschema/exclusion-and-extensions.php # pgschema boundary evidence
```

## Migration boundary

sqlite3def remains the preferred SQLite migration candidate. PostgreSQL migration tooling is deliberately undecided between psqldef and pgschema. Neither tool is needed for the direct construction path. kaly-db does not implement a diff engine and does not apply destructive migration plans automatically. psqldef evaluations must pin `legacy_ignore_quotes: false`; the reproducible default-mode exclusion churn and generated-column export loss are documented under `experiments/sqldef`.

## Explicitly deferred

No supported PHP code generator API, generic `QueryPlanGuard`, plugin system, persistent cross-run cache or complete migration CLI. `experiments/dx-026` is only a targeted generation prototype, not a committed public contract. MySQL is accepted in the catalog envelope for format evolution, but direct construction and inventory are not implemented for it in this slice.
