<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Schema\AssembledSchema;
use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SchemaInventory;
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
                'last_edited_at' => '2026-01-04 03:04:05+00:00',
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

    test('sqlite schema builder requires exceptions and rolls back invalid construction', static function (): void {
        $invalid = new AssembledSchema(
            driver: 'sqlite',
            sources: [],
            fixtures: [],
            schemaSql: 'CREATE TABLE rollback_probe (id INTEGER PRIMARY KEY); CREATE TABLE broken (id INTEGER',
            fixturesSql: '',
            schemaFingerprint: str_repeat('0', 64),
            preparedFingerprint: str_repeat('1', 64),
        );

        $silent = new PDO('sqlite::memory:');
        $silent->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        expect(static fn() => SchemaBuilder::build($silent, $invalid))->toThrow(LogicException::class, 'PDO::ERRMODE_EXCEPTION');

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        expect(static fn() => SchemaBuilder::build($pdo, $invalid))->toThrow(PDOException::class);
        expect($pdo->inTransaction())->toBe(false);
        $statement = $pdo->query("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = 'rollback_probe'");
        if ($statement === false) {
            throw new RuntimeException('Cannot inspect SQLite rollback result');
        }
        expect($statement->fetchColumn())->toBe(0);

        $structural = new AssembledSchema(
            driver: 'sqlite',
            sources: [],
            fixtures: [],
            schemaSql: 'CREATE TABLE structure_only (id INTEGER PRIMARY KEY)',
            fixturesSql: 'INSERT INTO structure_only (id) VALUES (1); CREATE TABLE broken_fixture (id INTEGER',
            schemaFingerprint: str_repeat('2', 64),
            preparedFingerprint: str_repeat('3', 64),
        );
        $schemaOnly = new PDO('sqlite::memory:');
        $schemaOnly->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        SchemaBuilder::buildSchema($schemaOnly, $structural);
        $statement = $schemaOnly->query('SELECT count(*) FROM structure_only');
        if ($statement === false) {
            throw new RuntimeException('Cannot inspect schema-only construction result');
        }
        expect($statement->fetchColumn())->toBe(0);
    }),

    test('sqlite inventory preserves literals implicit keys and sqlite-prefixed names', static function (): void {
        $first = new PDO('sqlite::memory:');
        $second = new PDO('sqlite::memory:');
        foreach ([$first, $second] as $pdo) {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }

        $first->exec("CREATE TABLE sqliteCache (id INTEGER PRIMARY KEY, payload TEXT DEFAULT 'a  b');
            CREATE TABLE parent (id INTEGER PRIMARY KEY);
            CREATE TABLE child (parent_id INTEGER REFERENCES parent);
            CREATE VIEW spaced AS SELECT 'a  b' AS value;");
        $second->exec("CREATE TABLE sqliteCache (id INTEGER PRIMARY KEY, payload TEXT DEFAULT 'a b');
            CREATE TABLE parent (id INTEGER PRIMARY KEY);
            CREATE TABLE child (parent_id INTEGER REFERENCES parent);
            CREATE VIEW spaced AS SELECT 'a  b' AS value;");

        $firstInventory = SchemaInventory::introspect($first);
        $secondInventory = SchemaInventory::introspect($second);
        expect($firstInventory->tables['sqliteCache'] ?? null)->notToBeNull();
        expect($firstInventory->tables['child']['foreignKeys'][0]['referencedColumns'] ?? null)->toBe(['id']);
        expect(SchemaInventory::differences($firstInventory, $secondInventory) === [])->toBe(false);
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
            'last_edited_at' => '2026-01-04 03:04:05+00:00',
        ];
        expect(static fn() => $case->db()->table('posts')->insert($row))->toThrow(PDOException::class);

        $row['status'] = 'draft';
        $row['author_id'] = 999;
        expect(static fn() => $case->db()->table('posts')->insert($row))->toThrow(PDOException::class);
    }),
];
