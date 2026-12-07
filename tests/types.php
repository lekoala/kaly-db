<?php

declare(strict_types=1);

/**
 * Static inference fixture: analyzed by `mago analyze`, never executed.
 * Each declared return type only passes if Mago infers the conditional `map:` return types.
 */

namespace Kaly\Db\Tests\Types;

use Generator;
use Kaly\Db\Database;
use Kaly\Db\Table;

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

/** @return array<string,mixed>|null */
function tableOne(Table $posts): ?array
{
    return $posts->fetchOneBy(['id' => 1]);
}

function lastId(Database $db): string|false
{
    return $db->lastInsertId();
}

/** Negative case: the mapped type must not widen to an unrelated class. */
function wrongMappedType(Database $db): ?Other
{
    // @mago-expect analysis:invalid-return-statement
    return $db->fetchOne('SELECT id FROM posts', map: Post::fromRow(...));
}

/** Negative case: whole-table writes through Table are rejected statically. */
function wholeTableWrites(Table $posts): void
{
    // @mago-expect analysis:invalid-argument
    $posts->delete([]);
    // @mago-expect analysis:invalid-argument
    $posts->update(['views' => 0], []);
}
