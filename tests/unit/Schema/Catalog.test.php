<?php

declare(strict_types=1);

use Kaly\Db\Schema\CatalogLoader;
use Kaly\Db\Schema\SqlAssembler;
use Kaly\Db\Tests\SchemaCatalogSandbox;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

$writeCatalog = static function (SchemaCatalogSandbox $sandbox, array $catalog): void {
    $sandbox->write('catalog.json', json_encode($catalog, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
};

return [
    test('catalog loads strict metadata and assembler is deterministic', static function () use ($writeCatalog): void {
        $sandbox = SchemaCatalogSandbox::create();
        try {
            $base = 'SELECT 0;';
            $authors = 'CREATE TABLE authors (id INTEGER PRIMARY KEY);';
            $posts = 'CREATE TABLE posts (id INTEGER PRIMARY KEY);';
            $fixture = 'INSERT INTO authors (id) VALUES (1);';
            $sandbox->write('schema/00-base.sql', $base);
            $sandbox->write('schema/tables/20-posts.sql', $posts);
            $sandbox->write('schema/tables/10-authors.sql', $authors);
            $sandbox->write('fixtures/reference.sql', $fixture);
            $writeCatalog($sandbox, [
                'version' => 1,
                'driver' => 'sqlite',
                'sources' => ['schema/00-base.sql', 'schema/tables/*.sql'],
                'fixtures' => ['fixtures/reference.sql'],
                'metadata' => ['application' => 'CatalogTest', 'freeform' => ['answers' => [42]]],
                'tables' => [
                    'authors' => [
                        'source' => 'schema/tables/10-authors.sql',
                        'metadata' => [
                            'owner' => 'Blog',
                            'nested' => ['volume' => 'small', 'tags' => ['reference']],
                        ],
                    ],
                    'posts' => ['source' => 'schema/tables/20-posts.sql'],
                ],
            ]);

            $catalog = CatalogLoader::load($sandbox->path . '/catalog.json');
            $assembled = SqlAssembler::assemble($catalog);
            $paths = array_map(static fn($source): string => $source->path, $assembled->sources);

            expect($paths)->toBe(['schema/00-base.sql', 'schema/tables/10-authors.sql', 'schema/tables/20-posts.sql']);
            expect($assembled->schemaSql)->toBe($base . "\n" . $authors . "\n" . $posts);
            expect($assembled->fixturesSql)->toBe($fixture);
            expect($assembled->schemaFingerprint)->toBe(SqlAssembler::assemble($catalog)->schemaFingerprint);
            expect($assembled->preparedFingerprint)->notToBe($assembled->schemaFingerprint);
            expect(strlen($assembled->schemaFingerprint))->toBe(64);
            expect($catalog->metadata['freeform']['answers'] ?? null)->toBe([42]);
            expect($catalog->tables['authors']->metadata['nested']['tags'] ?? null)->toBe(['reference']);

            $sandbox->write('fixtures/reference.sql', $fixture . "\nSELECT 1;");
            $changedFixture = SqlAssembler::assemble($catalog);
            expect($changedFixture->schemaFingerprint)->toBe($assembled->schemaFingerprint);
            expect($changedFixture->preparedFingerprint)->notToBe($assembled->preparedFingerprint);

            $sandbox->write('schema/tables/10-authors.sql', $authors . "\nSELECT 1;");
            $changedSchema = SqlAssembler::assemble($catalog);
            expect($changedSchema->schemaFingerprint)->notToBe($assembled->schemaFingerprint);
            expect($changedSchema->preparedFingerprint)->notToBe($assembled->preparedFingerprint);
        } finally {
            $sandbox->destroy();
        }
    }),

    test('invalid catalog envelopes are rejected strictly', static function () use ($writeCatalog): void {
        $sandbox = SchemaCatalogSandbox::create();
        try {
            $sandbox->write('schema/table.sql', 'SELECT 1;');
            $cases = [
                ['version' => 2, 'driver' => 'sqlite', 'sources' => ['schema/table.sql']],
                ['version' => 1, 'driver' => 'yaml', 'sources' => ['schema/table.sql']],
                ['version' => 1, 'driver' => 'sqlite', 'sources' => []],
                ['version' => 1, 'driver' => 'sqlite', 'sources' => ['schema/table.sql'], 'unexpected' => true],
                ['version' => 1, 'driver' => 'sqlite', 'sources' => ['schema/table.sql', 'schema/table.sql']],
                [
                    'version' => 1,
                    'driver' => 'sqlite',
                    'sources' => ['schema/table.sql'],
                    'tables' => ['posts' => ['source' => 'schema/table.sql', 'metadata' => ['valid']]],
                ],
                [
                    'version' => 1,
                    'driver' => 'sqlite',
                    'sources' => ['schema/table.sql'],
                    'metadata' => ['not-an-object-list'],
                ],
                ['version' => 1, 'driver' => 'sqlite', 'sources' => ['schema/table.sql'], 'fixtures' => null],
                ['version' => 1, 'driver' => 'sqlite', 'sources' => ['schema/table.sql'], 'tables' => null],
                ['version' => 1, 'driver' => 'sqlite', 'sources' => ['schema/table.sql'], 'metadata' => null],
                [
                    'version' => 1,
                    'driver' => 'sqlite',
                    'sources' => ['schema/table.sql'],
                    'tables' => ['posts' => ['source' => 'schema/table.sql', 'metadata' => null]],
                ],
            ];
            foreach ($cases as $case) {
                $writeCatalog($sandbox, $case);
                expect(static fn() => CatalogLoader::load($sandbox->path . '/catalog.json'))->toThrow(InvalidArgumentException::class);
            }

            $sandbox->write('catalog.json', '{"version":1,"driver":"sqlite","sources":{}}');
            expect(static fn() => CatalogLoader::load($sandbox->path . '/catalog.json'))->toThrow(InvalidArgumentException::class);
            $sandbox->write('catalog.json', '{');
            expect(static fn() => CatalogLoader::load($sandbox->path . '/catalog.json'))->toThrow(InvalidArgumentException::class);
        } finally {
            $sandbox->destroy();
        }
    }),

    test('resolved paths reject traversal duplicates unsafe symlinks and stale table references', static function () use (
        $writeCatalog,
    ): void {
        $sandbox = SchemaCatalogSandbox::create();
        try {
            $sandbox->write('schema/table.sql', 'SELECT 1;');
            $sandbox->write('schema/other.sql', 'SELECT 2;');
            $writeCatalog($sandbox, [
                'version' => 1,
                'driver' => 'sqlite',
                'sources' => ['schema/missing-*.sql'],
            ]);
            expect(static fn() => SqlAssembler::assemble(CatalogLoader::load($sandbox->path . '/catalog.json')))
                ->toThrow(RuntimeException::class);

            $writeCatalog($sandbox, [
                'version' => 1,
                'driver' => 'sqlite',
                'sources' => ['../outside.sql'],
            ]);
            expect(static fn() => CatalogLoader::load($sandbox->path . '/catalog.json'))->toThrow(InvalidArgumentException::class);

            $writeCatalog($sandbox, [
                'version' => 1,
                'driver' => 'sqlite',
                'sources' => ['schema/table.sql', 'schema/*.sql'],
            ]);
            expect(static fn() => SqlAssembler::assemble(CatalogLoader::load($sandbox->path . '/catalog.json')))
                ->toThrow(RuntimeException::class);

            $writeCatalog($sandbox, [
                'version' => 1,
                'driver' => 'sqlite',
                'sources' => ['schema/table.sql'],
                'tables' => ['posts' => ['source' => 'schema/other.sql']],
            ]);
            expect(static fn() => SqlAssembler::assemble(CatalogLoader::load($sandbox->path . '/catalog.json')))
                ->toThrow(RuntimeException::class);

            $sandbox->write('fixtures/reference.sql', 'SELECT 1;');
            $writeCatalog($sandbox, [
                'version' => 1,
                'driver' => 'sqlite',
                'sources' => ['schema/table.sql'],
                'fixtures' => ['schema/table.sql'],
            ]);
            expect(static fn() => SqlAssembler::assemble(CatalogLoader::load($sandbox->path . '/catalog.json')))
                ->toThrow(RuntimeException::class, 'both source and fixture');

            $outside = sys_get_temp_dir() . '/kaly-db-outside-' . bin2hex(random_bytes(4)) . '.sql';
            file_put_contents($outside, 'SELECT 3;');
            $link = $sandbox->path . '/schema/linked.sql';
            if (@symlink($outside, $link)) {
                $writeCatalog($sandbox, [
                    'version' => 1,
                    'driver' => 'sqlite',
                    'sources' => ['schema/linked.sql'],
                ]);
                expect(static fn() => SqlAssembler::assemble(CatalogLoader::load($sandbox->path . '/catalog.json')))
                    ->toThrow(RuntimeException::class);
                unlink($link);
            }
            unlink($outside);

            $insideLink = $sandbox->path . '/schema/inside-link.sql';
            if (@symlink($sandbox->path . '/schema/table.sql', $insideLink)) {
                $writeCatalog($sandbox, [
                    'version' => 1,
                    'driver' => 'sqlite',
                    'sources' => ['schema/inside-link.sql'],
                ]);
                $assembled = SqlAssembler::assemble(CatalogLoader::load($sandbox->path . '/catalog.json'));
                expect($assembled->sources[0]->path)->toBe('schema/table.sql');
            }
        } finally {
            $sandbox->destroy();
        }
    }),
];
