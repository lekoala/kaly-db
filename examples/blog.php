<?php

declare(strict_types=1);

require dirname(__DIR__) . '/tests/bootstrap.php';

use Kaly\Db\Database;
use Kaly\Db\DateTimeEncoder;
use Kaly\Db\Sql;

// Standalone demonstration. No Kaly application or YAML required.
$db = Database::connect('sqlite::memory:', encoders: [new DateTimeEncoder()]);
$db->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, views INTEGER NOT NULL DEFAULT 0, published_at TEXT NULL)');
$posts = $db->table('posts');
$posts->insert(['id' => 1, 'title' => 'A first post']);

// In a real use case, use the application's ClockInterface::now().
$now = new DateTimeImmutable('2026-01-02T03:04:05Z');
$db->transactional(static function (Database $tx) use ($now): void {
    $tx->table('posts')->update(['published_at' => $now], ['id' => 1, 'published_at' => null]);
    $tx->table('posts')->update(['views' => Sql::expr('views + 1')], ['id' => 1]);
});

final readonly class PostSummary
{
    public function __construct(
        public int $id,
        public string $title,
    ) {}

    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (string) $row['title']);
    }
}

$summaries = $db->fetchAll('SELECT id, title FROM posts WHERE published_at IS NOT NULL ORDER BY id', map: PostSummary::fromRow(...));
var_export($summaries);
echo PHP_EOL;
