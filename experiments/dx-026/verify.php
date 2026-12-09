#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Schema\CatalogLoader;
use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SqlAssembler;
use KalyDbExperiment\Dx026\Generated\AuthorsRow;
use KalyDbExperiment\Dx026\Generated\PostRow;
use KalyDbExperiment\Dx026\Generated\Tables;
use KalyDbExperiment\Dx026\PostStatus;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/PostStatus.php';
foreach (glob(__DIR__ . '/generated/*.php') ?: [] as $file) {
    require_once $file;
}

/** Smoke-test the generated DX-026 files against the prepared SQLite blog schema. */

$root = dirname(__DIR__, 2);
$catalog = CatalogLoader::load($root . '/examples/blog-schema/sqlite/catalog.json');
$schema = SqlAssembler::assemble($catalog);
$db = Database::connect('sqlite::memory:');
SchemaBuilder::build($db->pdo(), $schema);

$tables = new Tables($db);
$post = $tables->posts()->fetchOneBy(['slug' => 'hello-kaly']);
if (!$post instanceof PostRow) {
    throw new RuntimeException('Generated posts mapper did not return a PostRow');
}
if ($post->status !== PostStatus::Published) {
    throw new RuntimeException('Generated enum mapping failed');
}
if ($post->metadata !== ['featured' => true]) {
    throw new RuntimeException('Generated JSON mapping failed');
}
if ($post->rating !== '9.50') {
    throw new RuntimeException('Generated decimal mapping failed');
}
if ($post->publishedAt?->format('Y-m-d H:i:s.uP') !== '2026-01-02 03:04:05.000000+00:00') {
    throw new RuntimeException('Generated dateTime mapping failed');
}

$draft = $tables->posts()->fetchOneBy(['slug' => 'draft-notes']);
if (!$draft instanceof PostRow || $draft->publishedAt !== null) {
    throw new RuntimeException('Generated nullable dateTime mapping failed');
}

$author = $tables->authors()->fetchOneBy(['id' => $post->authorId]);
if (!$author instanceof AuthorsRow || $author->email !== 'alice@example.test') {
    throw new RuntimeException('Generated authors mapper failed');
}

echo 'generated smoke: ' . $post->slug . ' by ' . $author->email . "\n";
