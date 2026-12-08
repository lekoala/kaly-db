<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Tests\SchemaBlog\SqliteCommittedDatabase;
use Kaly\Db\Tests\SchemaBlog\SqliteTransactionalDatabase;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('sqlite worker baseline is copied and committed writes are visible externally', static function (
        SqliteCommittedDatabase $case,
    ): void {
        $db = $case->db();
        expect($db->table('posts')->count())->toBe(2);
        expect($db->fetchValue('SELECT count(*) FROM published_posts'))->toBe(1);

        $db->transactional(static function (Database $db): void {
            $db->table('posts')->insert([
                'id' => 3,
                'author_id' => 2,
                'slug' => 'committed-copy',
                'title' => 'Committed copy',
                'status' => 'published',
                'metadata' => '{}',
                'rating' => '1.00',
                'published_at' => '2026-01-04 03:04:05+00:00',
                'updated_at' => '2026-01-04 03:04:05+00:00',
            ]);
        });

        $second = new PDO('sqlite:' . $case->path);
        $statement = $second->query('SELECT count(*) FROM posts');
        if ($statement === false) {
            throw new RuntimeException('Cannot count copied SQLite posts');
        }
        expect($statement->fetchColumn())->toBe(3);
        $second = null;
    }),

    test('sqlite nested transactions remain refused', static function (SqliteCommittedDatabase $case): void {
        expect(static fn() => $case->db()->transactional(static fn(Database $db) => $db->transactional(static fn() => null)))
            ->toThrow(LogicException::class, 'Nested transactions are not supported');
        expect($case->db()->table('posts')->count())->toBe(2);
    }),

    test('sqlite transactional resources expose the same refusal contract', static function (SqliteTransactionalDatabase $case): void {
        expect(static fn() => $case->db()->transactional(static fn() => null))
            ->toThrow(LogicException::class, 'Nested transactions are not supported');
        expect($case->db()->table('posts')->count())->toBe(2);
    }),

    test('sqlite reference schema enforces status and foreign keys behaviorally', static function (SqliteCommittedDatabase $case): void {
        $row = [
            'id' => 4,
            'author_id' => 1,
            'slug' => 'invalid-status',
            'title' => 'Invalid status',
            'status' => 'unknown',
            'metadata' => '{}',
            'rating' => '0.00',
            'published_at' => null,
            'updated_at' => '2026-01-04 03:04:05+00:00',
        ];
        expect(static fn() => $case->db()->table('posts')->insert($row))->toThrow(PDOException::class);

        $row['status'] = 'draft';
        $row['author_id'] = 999;
        expect(static fn() => $case->db()->table('posts')->insert($row))->toThrow(PDOException::class);
    }),
];
