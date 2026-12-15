<?php

declare(strict_types=1);

/**
 * Static inference fixture: analyzed by `mago analyze`, never executed.
 * Each declared return type only passes if Mago infers the conditional `map:` return types.
 */

namespace Kaly\Db\Tests\Types;

use Generator;
use Kaly\Db\Database;
use Kaly\Db\Postgres\PostgresTable;
use Kaly\Db\Postgres\QueryPlan;
use Kaly\Db\Row;
use Kaly\Db\Sql;
use Kaly\Db\Table;
use Kaly\Db\TransactionManager;

final readonly class Post
{
    public function __construct(
        public int $id,
    ) {}

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id']);
    }
}

final readonly class Other {}

enum TypePostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

final readonly class PostTables
{
    public function __construct(
        private Database $db,
    ) {}

    /** @return Table<Post> */
    public function posts(): Table
    {
        return $this->db->table('posts', map: Post::fromRow(...));
    }
}

/** @return array<string,mixed>|null */
function rawOne(Database $db): ?array
{
    return $db->fetchOne('SELECT id FROM posts WHERE id = ?', [1]);
}

function mappedOne(Database $db): ?Post
{
    return $db->fetchOne('SELECT id FROM posts WHERE id = ?', [1], map: Post::fromRow(...));
}

/** @return list<array<string,mixed>> */
function rawAll(Database $db): array
{
    return $db->fetchAll('SELECT id FROM posts');
}

/** @return list<Post> */
function mappedAll(Database $db): array
{
    return $db->fetchAll('SELECT id FROM posts', map: Post::fromRow(...));
}

/** @return list<int> */
function closureAll(Database $db): array
{
    return $db->fetchAll('SELECT id FROM posts', map: static fn(array $row): int => (int) $row['id']);
}

/** @return Generator<int,Post,void,void> */
function mappedIterate(Database $db): Generator
{
    return $db->iterate('SELECT id FROM posts', map: Post::fromRow(...));
}

/** @return Generator<int,array<string,mixed>,void,void> */
function rawIterate(Database $db): Generator
{
    return $db->iterate('SELECT id FROM posts');
}

function transactionResult(Database $db): int
{
    return $db->transactional(static fn(Database $tx): int => $tx->execute('DELETE FROM posts WHERE id = ?', [1]));
}

function managedTransactionResult(TransactionManager $transactions): int
{
    return $transactions->transactional(static fn(Database $tx): int => $tx->execute('DELETE FROM posts WHERE id = ?', [1]));
}

/**
 * @param Table<array<string,mixed>> $posts
 * @return array<string,mixed>|null
 */
function tableOne(Table $posts): ?array
{
    return $posts->fetchOneBy(['id' => 1]);
}

/** @return Table<array<string,mixed>> */
function unmappedTable(Database $db): Table
{
    return $db->table('posts');
}

/** @return Table<Post> */
function mappedTable(Database $db): Table
{
    return $db->table('posts', map: Post::fromRow(...));
}

/** @return list<array<string,mixed>> */
function unmappedTableRows(Database $db): array
{
    return $db->table('posts')->fetchBy();
}

/** @return list<Post> */
function mappedTableRows(Database $db): array
{
    return $db->table('posts', map: Post::fromRow(...))->fetchBy();
}

function mappedTableOne(Database $db): ?Post
{
    return $db->table('posts', map: Post::fromRow(...))->fetchOneBy(['id' => 42]);
}

/** @return array<string,mixed> */
function unmappedTableGetOrCreate(Database $db): array
{
    return $db->postgres()->table('posts')->getOrCreate(['id' => 42]);
}

function mappedTableGetOrCreate(Database $db): Post
{
    return $db
        ->postgres()
        ->table('posts', map: Post::fromRow(...))
        ->getOrCreate(['id' => 42]);
}

function occasionalTableGetOrCreate(Database $db): Post
{
    return $db
        ->table('posts', map: Post::fromRow(...))
        ->postgres()
        ->getOrCreate(['id' => 42]);
}

function postgresInsertIfNotExists(Database $db): bool
{
    return $db->postgres()->table('posts')->insertIfNotExists(['id' => 42]);
}

function postgresUpsert(Database $db): int
{
    return $db->postgres()->table('posts')->upsert(['id' => 42], ['title' => 'new'], ['title']);
}

function postgresExplain(Database $db): QueryPlan
{
    return $db->postgres()->explain('SELECT id FROM posts WHERE id = ?', [42]);
}

/** @return PostgresTable<Post> */
function mappedPostgresTable(Database $db): PostgresTable
{
    return $db->postgres()->table('posts', map: Post::fromRow(...));
}

/** @return list<Post> */
function mappedPostgresRows(Database $db): array
{
    return $db
        ->postgres()
        ->table('posts', map: Post::fromRow(...))
        ->fetchBy();
}

/** @return Table<Post> */
function catalogTable(PostTables $tables): Table
{
    return $tables->posts();
}

/** @return list<Post> */
function catalogRows(PostTables $tables): array
{
    return $tables->posts()->fetchBy();
}

/** @return list<Post> */
function catalogAllRows(PostTables $tables): array
{
    return $tables->posts()->fetchAll();
}

function catalogOne(PostTables $tables): ?Post
{
    return $tables->posts()->fetchOneBy(['id' => 42]);
}

function lastId(Database $db): string|false
{
    return $db->lastInsertId();
}

function rowEnum(Row $row): TypePostStatus
{
    return $row->enum('status', TypePostStatus::class);
}

function rowEnumOrNull(Row $row): ?TypePostStatus
{
    return $row->enumOrNull('status', TypePostStatus::class);
}

/** @return array<string,mixed> */
function rowJsonMap(Row $row): array
{
    return $row->jsonMap('metadata');
}

/** @return list<mixed>|null */
function rowJsonListOrNull(Row $row): ?array
{
    return $row->jsonListOrNull('tags');
}

/** Negative case: the mapped type must not widen to an unrelated class. */
function wrongMappedType(Database $db): ?Other
{
    // @mago-expect analysis:invalid-return-statement
    return $db->fetchOne('SELECT id FROM posts', map: Post::fromRow(...));
}

/** Negative case: the table-mapped type must not widen to an unrelated class. */
function wrongMappedTableType(Database $db): ?Other
{
    // @mago-expect analysis:invalid-return-statement
    return $db->table('posts', map: Post::fromRow(...))->fetchOneBy(['id' => 42]);
}

/** Negative case: whole-table writes through Table are rejected statically. */
function wholeTableWrites(Table $posts): void
{
    // @mago-expect analysis:invalid-argument
    $posts->delete([]);
    // @mago-expect analysis:invalid-argument
    $posts->update(['views' => 0], []);
    // @mago-expect analysis:invalid-argument
    $posts->delete(Sql::expr('id = ?', [1]));
    // @mago-expect analysis:invalid-argument
    $posts->update(['views' => 0], Sql::expr('id = ?', [1]));
}
