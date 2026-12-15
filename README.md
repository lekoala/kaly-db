# kaly-db

**PDO, with less boilerplate.**

Native SQL. Typed results. Explicit transactions.

PHP 8.4+ · SQLite · PostgreSQL · MySQL · Zero package dependencies

kaly-db keeps SQL in your hands and removes the prepare/bind/fetch ceremony around it. It is not a query builder, an ORM or a migration framework.

## Installation

```sh
composer require lekoala/kaly-db
```

Requires PHP 8.4+ and the PDO driver for your database.

## Quick start

```php
use Kaly\Db\Database;

$db = Database::connect('sqlite:app.sqlite'); // connects on first use

$posts = $db->fetchAll(
    'SELECT * FROM posts WHERE status = ? ORDER BY id DESC',
    ['published'],
);
```

Every query method takes SQL and a positional or named parameter array. Rows are ordinary associative arrays unless you ask for explicit mapping.

## Simple CRUD

```php
$posts = $db->table('posts');

$posts->insert(['title' => 'Hello', 'views' => 0]);
$post = $posts->fetchOneBy(['id' => 1]);
$published = $posts->fetchBy(['status' => 'published'], orderBy: ['id' => 'DESC'], limit: 20);
$posts->update(['title' => 'Updated'], ['id' => 1]);
$posts->delete(['id' => 1]);
```

Read criteria are small equality/`AND`/`IS NULL` arrays, or one explicit trusted SQL fragment when needed. Empty write criteria are rejected; complex predicates, joins and projections stay native SQL.

## Typed results

```php
$posts = $db->table('posts', map: PostRow::fromRow(...));

$published = $posts->fetchBy(['status' => 'published']);
// list<PostRow>
```

Mapping is explicit and local: no reflection, no automatic hydration and no identity map. Use `Row` inside your mapper when strict scalar, JSON, decimal, enum or date-time decoding is needed.

## Explicit transactions

```php
$db->transactional(function (Database $tx) use ($id): void {
    $tx->table('posts')->update(['views' => 0], ['id' => $id]);
    $tx->execute('INSERT INTO audit_log (event) VALUES (?)', ['post.reset']);
});
```

The callback commits when it returns and rolls back when it throws. Nested composition is available explicitly through `TransactionManager`; nothing joins a transaction silently.

## PostgreSQL

PostgreSQL-native tables add targeted conflict operations without weakening the common API:

```php
$pg = Database::connect('pgsql:host=localhost;dbname=app', 'app', $password);
$users = $pg->postgres()->table('users');

$user = $users->getOrCreate(['email' => $email]);
$inserted = $users->insertIfNotExists(['email' => $email]);
$count = $users->upsert(['email' => $email], ['name' => $name], ['name']);
```

`Database::postgres()->explain()` inspects JSON query plans without executing the statement. `insertIfNotExists()` and `upsert()` require PostgreSQL 9.5+; `getOrCreate()` requires PostgreSQL 19+.

## More features

- strict input parameters, JSON/LOB binding, date-time and custom encoders;
- strict output decoding through explicit row mappers;
- nested transaction scopes with driver-aware savepoint behavior;
- query events, recorders, repeated-read facts and opt-in parameter fingerprints;
- large-result streaming notes for real PDO driver behavior;
- experimental SQL-first schema catalogs and disposable test databases.

## Documentation

Start with the [documentation index](docs/README.md):

- [Queries, connections and results](docs/queries.md)
- [Tables, CRUD and typed catalogs](docs/tables.md)
- [Values, parameters and row decoding](docs/types.md)
- [Transactions and savepoints](docs/transactions.md)
- [PostgreSQL features](docs/postgresql.md)
- [Observing queries](docs/observability.md)
- [Persistence design guidance](docs/persistence.md)
- [Schema tooling experiments](docs/schema.md)
- [Design notes](docs/design.md)
- [Large results research](docs/streaming.md)
- [Validation and development matrix](docs/validation.md)

## Development

```sh
make test         # format/lint/analyze plus the SQLite suite
make test-docker  # disposable engine matrix on PHP 8.4 by default
```

See [validation](docs/validation.md) for the complete matrix, disposable database variables and optional schema/provisioning checks.

## Versioning

Versions follow SemVer. Until 1.0, a minor release (0.x) may contain breaking changes; they are listed in the [changelog](CHANGELOG.md).

## License

MIT
