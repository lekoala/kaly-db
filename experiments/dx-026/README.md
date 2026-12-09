# DX-026 — targeted generation prototype

This experiment evaluates the first useful slice of schema-driven generation: application-owned `Tables` methods, readonly row classes and `Row`-based mappers. It is not a supported generator API and adds no runtime responsibility to kaly-db.

## Inputs

The prototype uses the existing SQLite blog catalog. SQL remains the source of truth for storage; `SchemaInventory` supplies deployed table names, column order, declared types, nullability and primary keys. Catalog metadata only supplies PHP representation hints when SQL is ambiguous:

```json
{
  "metadata": {
    "php": {
      "namespace": "KalyDbExperiment\\Dx026\\Generated"
    }
  },
  "tables": {
    "posts": {
      "metadata": {
        "php": {
          "class": "PostRow",
          "columns": {
            "metadata": "jsonMap",
            "rating": "decimal",
            "published_at": "dateTime",
            "updated_at": "dateTime",
            "status": { "enum": "KalyDbExperiment\\Dx026\\PostStatus" }
          }
        }
      }
    }
  }
}
```

The hint vocabulary deliberately reuses `Row` accessor names. Enums remain application-owned classes referenced by the generated mapper; the prototype does not generate them.

Class metadata follows convention plus explicit exceptions. The default row class is the PascalCase table name plus `Row` (`authors` → `AuthorsRow`), with no English inflector. `php.class` is an explicit override (as with `PostRow` above), and `php.columns` is optional. Tables needing no representation hints need no table-level `php` metadata at all.

## Commands

```sh
php experiments/dx-026/generate.php
composer test:dx026  # regenerate-and-diff check plus smoke verification
vendor/bin/mago analyze experiments/dx-026
```

`generate.php` writes deterministic files under `generated/`; `--check` regenerates in memory and fails if committed output is stale or unexpected. It builds only structural schema SQL through `SchemaBuilder::buildSchema()`, so fixture validity does not affect generation. `verify.php` builds the prepared SQLite blog schema, fixtures included, and reads rows through the generated `Tables` catalog.

Generated files carry a `@generated` provenance marker. Generation refuses symlinked outputs and any existing PHP file without that marker, deletes only stale files carrying it, checks writes and leaves unchanged files untouched. Output uses a fixed vertical canonical form rather than line-width-sensitive rendering.

## Evidence captured on 2026-12-09

Environment: PHP 8.4.15, SQLite 3.45.2, Linux x86_64.

```text
generated smoke: hello-kaly by alice@example.test
Generated files are up to date
vendor/bin/mago analyze experiments/dx-026: no issues
non-generated PHP output: overwrite refused, application file unchanged
broken fixture SQL: structural generation succeeded
bare "enum" hint: rejected without an enum class
single INTEGER primary key without explicit NOT NULL: rejected as ambiguous
TEXT primary key without explicit NOT NULL: generated as nullable
unchanged generated files: not rewritten
```

A controlled mutation copied the catalog, renamed `posts.title` to `headline` in the structural schema, then regenerated into a temporary directory. Fixtures are irrelevant to this generation path. The regenerated row contained:

```php
public string $headline,
// ...
headline: $r->string('headline'),
```

This is the intended regeneration loop: SQL and hints change, generated PHP changes, and ordinary static analysis can then find incompatible call sites. The mutation itself was temporary and is not committed.

## Findings

- `SchemaInventory` is sufficient for this narrow read-model slice: table membership, column order, names, declared types and nullability came from the database, not SQL parsing.
- SQLite permits NULL in some legacy primary keys and native catalogs do not distinguish ascending rowid aliases from the `INTEGER PRIMARY KEY DESC` exception. The prototype therefore refuses a single `INTEGER` primary key without explicit `NOT NULL` instead of guessing, while other catalog-nullability facts remain usable. The blog schema declares `INTEGER PRIMARY KEY NOT NULL`.
- Natural mapping is enough for `INTEGER`/`TEXT`/`REAL` in this schema. Representation hints are only needed for decimal text, JSON, timestamps and enums.
- The generated `PostRow` mapper matches the manually validated shape in `examples/typed-blog.php`; generation does not need a new type system or runtime mapper contract. `authors` intentionally demonstrates the deterministic `AuthorsRow` default rather than paying an inflection or override cost.
- Importing an application enum works cleanly. Generating PHP enums is a separate question because SQLite CHECK constraints are not machine-readable inventory facts and PostgreSQL enum labels alone do not provide PHP case names.
- A regenerate-and-diff check is enough for this prototype. If generation becomes supported, `db:check` must include catalog PHP hints in its stale-output contract even though metadata intentionally does not affect schema fingerprints.

## Current limits

SQLite only; PostgreSQL type mapping is deliberately not implemented here. Supported storage types are limited to the blog schema (`INTEGER`, `TEXT`, `REAL`) and unsupported or incompatible hints fail rather than falling back to `mixed`. The prototype does not generate insert/update shapes, index-backed methods, repositories, PostgreSQL enums, namespaced SQL tables or application custom mappers. It does not solve write-side typing; the blog edit-form experiment should provide that evidence first.
