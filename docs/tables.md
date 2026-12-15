# Tables, CRUD and typed catalogs

`Table` is deliberately small: ordinary CRUD on one named table, with explicit criteria and no schema knowledge. Native SQL remains the answer outside that contract.

## CRUD operations

```php
use Kaly\Db\Sql;

$users = $db->table('users');

$users->insert(['id' => 7, 'email' => $email]);
$users->insertMany([$row1, $row2]);
$users->fetchOneBy(['id' => 7]);
$users->fetchAll(orderBy: ['id' => 'ASC']);
$users->fetchBy(['active' => true], orderBy: ['id' => 'ASC'], limit: 50, offset: 100);
$users->update(['email' => $email], ['id' => 7]);
$users->delete(['id' => 7]);
$users->truncate();
$users->exists(['email' => $email]);
$users->count(['active' => true]);

$active = Sql::expr('active = ? AND email LIKE ?', [true, '%@example.test']);
$users->fetchBy($active, orderBy: ['id' => 'ASC'], limit: 50);
$users->count($active);
```

Read criteria are either an associative array or one `SqlFragment`. The array keeps its deliberately small semantics: equality comparisons joined with `AND`, with PHP `null` becoming `IS NULL`. A fragment is the trusted SQL predicate after `WHERE`, with positional parameters; it is developer-written SQL, never user input. Fragments are inserted verbatim, so identifiers inside them need the same validation or allowlisting as native SQL. A leading `WHERE` keyword is a programming error and fails before execution. The same fragment can be reused across `fetchBy()`, `fetchOneBy()`, `exists()` and `count()`. Writes intentionally remain array-only: complex updates and deletes stay native SQL, as do joins, subqueries, aggregations, projections and general upserts.

Empty array read criteria select all rows and generate no artificial `WHERE` clause. `fetchAll()` is the discoverable form of that whole-table read and delegates to the same machinery as `fetchBy([])`. `fetchOneBy()` returns the first matching row or `null`; it does not prove uniqueness. Ordering is always explicit: without `orderBy`, row order is database-defined.

`Sql::and()` and `Sql::or()` compose fragments without becoming a predicate language: they only preserve explicit grouping and positional parameter order. Empty compositions fail rather than silently becoming true or false.

```php
use Kaly\Db\Sql;

$conditions = [Sql::expr('tenant = ?', [$tenant])];
if ($search !== '') {
    $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    $conditions[] = Sql::or(
        Sql::expr("name LIKE ? ESCAPE '!'", [$pattern]),
        Sql::expr("email LIKE ? ESCAPE '!'", [$pattern]),
    );
}

$where = Sql::and(...$conditions);
$total = $users->count($where);
$rows = $users->fetchBy($where, orderBy: ['id' => 'ASC'], limit: 20, offset: 40);
```

## Filter by civil date

For a timestamp column, use a half-open range: `WHERE created_at >= :start AND created_at < :end`. Include the start of the requested date and exclude the start of the next date, both in the application's chosen timezone. A civil day can be shorter or longer than 24 hours, so calculate the next calendar boundary rather than adding a fixed duration.

Local midnight may not exist, so derive both bounds independently from the requested civil dates rather than from the normalized start time. In `America/Sao_Paulo`, 2018-11-04 starts at `01:00:00-02:00` because midnight is skipped. Deriving the end with `$start->modify('+1 day')` would produce `2018-11-05 01:00:00-02:00` and wrongly include the first hour of the next civil date; the correct exclusive end is `2018-11-05 00:00:00-02:00`.

```php
use Kaly\Db\Sql;

$zone = new DateTimeZone('Europe/Paris');
$day = '2026-03-29';
$nextDay = (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$start = new DateTimeImmutable($day, $zone);
$end = new DateTimeImmutable($nextDay, $zone);

$rows = $events->fetchBy(Sql::expr('created_at >= ? AND created_at < ?', [$start, $end]));
```

The example assumes an instant column or consistently encoded UTC text, and a connection configured with [`DateTimeEncoder`](types.md#dates). Otherwise bind strings that match the column's representation. An inclusive end such as `23:59:59` can miss fractional seconds; `BETWEEN` includes both endpoints, so using the next midnight with `BETWEEN` also includes the first instant of the next date. Half-open ranges let adjacent dates share a boundary without overlap.

## Write contracts and identifiers

**No accidental whole-table writes.** `update()` and `delete()` require non-empty criteria. They throw at runtime, and their signatures declare `non-empty-array` so static analysis flags a possibly empty `$where` before it ships. To delete every row on purpose, call `truncate()`; to update every row on purpose, use native SQL.

`truncate()` is explicit whole-table removal: SQLite uses `DELETE FROM`, while PostgreSQL and MySQL use `TRUNCATE TABLE` without `CASCADE` or sequence options. Rollback, sequence and trigger consequences remain driver-specific. MySQL refuses the call inside an active transaction because `TRUNCATE` would commit it implicitly; kaly-db never falls back silently to `DELETE`. For an atomic fixture refresh, wrap ordinary `DELETE` and `executeScript()` in `transactional()` only when every statement is transactional on the active engine. MySQL DDL such as `CREATE TABLE` can commit implicitly and prevent rollback after a later failure; see the [transaction limitations](transactions.md).

`insertMany()` sends one statement, requires the same columns in every row and returns `0` for an empty batch. Mind your driver's placeholder limit on large batches.

For computed values, `Sql::expr()` inserts a trusted SQL fragment with its own positional parameters:

```php
use Kaly\Db\Sql;

$posts->update(['views' => Sql::expr('views + ?', [1])], ['id' => 1]);
```

**Identifiers.** Table and column names must start with a letter or underscore and then use only letters, digits and underscores (`schema.table` allowed). They are quoted for the driver. Invalid names are rejected, never "cleaned". Quoting is not authorization: if a user picks a column or sort order, check it against your own allowlist first. `Sql::expr()` is for developer-written SQL only.

## Typed tables and table catalogs

There are two supported levels of access. Generic, schema-independent access returns native PDO rows:

```php
$rows = $db->table('posts')->fetchBy(); // list<array<string,mixed>>
```

A table can also carry one explicit row mapper. The mapper is any callable with the same semantics as `Database::fetchAll(..., map: ...)`; a static `fromRow()` method is only an application convention:

```php
$posts = $db->table('posts', map: PostRow::fromRow(...)); // Table<PostRow>

$rows = $posts->fetchBy();                    // list<PostRow>
$post = $posts->fetchOneBy(['id' => 42]);      // ?PostRow
```

Mapping affects row reads only. `insert()`, `insertMany()`, `update()`, `delete()` and `truncate()` still take explicit arrays or criteria and never convert objects back into rows. PostgreSQL `getOrCreate()` writes arrays but returns its row through the mapper (see [PostgreSQL features](postgresql.md)), while `insertIfNotExists()` and `upsert()` return write outcomes without invoking it. `count()` and `exists()` do not invoke the mapper. Constructing the table still does not connect or map anything. There is no per-query mapper override on `Table`: use native SQL through `Database` for projections and specialized queries. If a mapper itself returns `null`, `fetchOneBy()` cannot distinguish that present row from a missing row; row mappers should normally produce a value.

For an application schema, write a small ordinary PHP catalog yourself. It is not a runtime registry, base class or framework integration:

```php
use Kaly\Db\Database;
use Kaly\Db\Table;

final readonly class Tables
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return Table<PostRow> */
    public function posts(): Table
    {
        return $this->db->table('posts', map: PostRow::fromRow(...));
    }
}

final readonly class PostsRepository
{
    public function __construct(
        private Tables $tables,
    ) {}

    /** @return list<PostRow> */
    public function findPublished(): array
    {
        return $this->tables->posts()->fetchBy(
            ['status' => PostStatus::Published], // backed enums bind their backing value
            ['published_at' => 'DESC'],
        );
    }
}
```

For a PostgreSQL application schema, the same catalog can centralize the engine choice and expose native operations without repeating `postgres()` at every call site:

```php
use Kaly\Db\Postgres\PostgresTable;

final readonly class PostgresTables
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return PostgresTable<TagRow> */
    public function tags(): PostgresTable
    {
        return $this->db->postgres()->table('tags', map: TagRow::fromRow(...));
    }
}

$tag = $tables->tags()->getOrCreate(['name' => $name]);
```

The catalog documents available tables, centralizes SQL names and mappers, propagates generic types to IDEs and static analysis, and is a natural constructor-injected dependency. Ordering and business filtering stay in repositories. Because `Database::transactional()` invokes its callback with the same pinned `Database` instance, a catalog built from that instance remains usable inside the transaction alongside native SQL:

```php
$tables = new Tables($db);

$db->transactional(function (Database $tx) use ($tables, $slug): void {
    $post = $tables->posts()->fetchOneBy(['slug' => $slug]);
    $tx->execute('INSERT INTO audit_log (event) VALUES (?)', ['post.read']);
});
```

The generated-code shape is demonstrated manually in [examples/typed-blog.php](../examples/typed-blog.php), including readonly rows, a backed enum, `Row`-based strict mapper decoding and a repository. That file is also the minimal probe for manual Intelephense verification: no consumer-side `@var` annotations are needed to type `$published` or repository results. The catalog is the PHP representation of the schema, not an ORM.
