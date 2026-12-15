<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Tests\SchemaBlog\PostgresCommittedCase;
use Kaly\Db\Tests\SchemaBlog\PostgresSchemaReset;
use Kaly\Db\Tests\SchemaBlog\PostgresServer;
use Kaly\Db\Tests\SchemaBlog\PostgresTransactionalCase;

use function Kaly\Tests\expect;
use function Kaly\Tests\skipIf;
use function Kaly\Tests\test;

return skipIf(!PostgresServer::configured(), 'Set KALY_DB_TEST_DSN to a disposable pgsql database for PostgreSQL schema-blog tests', [
    test('postgresql worker database accepts committed application transactions', static function (PostgresCommittedCase $case): void {
        $db = $case->db();
        expect($db->table('posts')->count())->toBe(2);
        expect($db->fetchValue('SELECT count(*) FROM published_posts'))->toBe(1);

        $db->transactional(static function (Database $db): void {
            $db->table('posts')->insert([
                'id' => 3,
                'author_id' => 2,
                'slug' => 'committed-postgres',
                'title' => 'Committed PostgreSQL',
                'status' => 'published',
                'metadata' => '{}',
                'rating' => 1.0,
                'published_at' => '2026-01-04 03:04:05+00:00',
                'last_edited_at' => '2026-01-04 03:04:05+00:00',
            ]);
        });

        expect($case->db()->table('posts')->count())->toBe(3);
    }),

    test('postgresql fixture reset restores the prepared reference state', static function (PostgresCommittedCase $case): void {
        expect($case->db()->table('posts')->count())->toBe(2);
        $case->db()->execute('DELETE FROM posts');
        expect($case->db()->table('posts')->count())->toBe(0);

        PostgresSchemaReset::restore($case->pdo());
        expect($case->db()->table('posts')->count())->toBe(2);
        expect($case->db()->table('authors')->count())->toBe(2);
    }),

    test('postgresql nested transactions remain refused', static function (PostgresTransactionalCase $case): void {
        expect(static fn() => $case->db()->transactional(static fn() => null))
            ->toThrow(LogicException::class, 'Nested transactions are not supported');
        expect($case->db()->table('posts')->count())->toBe(2);
    }),

    test('postgresql generated search column and enum constraints are behavioral', static function (PostgresCommittedCase $case): void {
        $matches = $case->db()->fetchValue("SELECT count(*) FROM posts WHERE slug = ? AND search @@ plainto_tsquery('english', 'kaly')", [
            'hello-kaly',
        ]);
        expect($matches)->toBe(1);

        expect(static fn() => $case->db()->table('posts')->insert([
            'id' => 4,
            'author_id' => 1,
            'slug' => 'invalid-status',
            'title' => 'Invalid status',
            'status' => 'unknown',
            'metadata' => '{}',
            'rating' => 0,
            'published_at' => null,
            'last_edited_at' => '2026-01-04 03:04:05+00:00',
        ]))
            ->toThrow(PDOException::class);
    }),
]);
