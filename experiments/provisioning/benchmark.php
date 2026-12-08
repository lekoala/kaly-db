#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Tests\SchemaBlog\BlogSchema;
use Kaly\Db\Tests\SchemaBlog\PostgresSchemaReset;
use Kaly\Db\Tests\SchemaBlog\PostgresServer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * Reproducible micro-benchmark for the small blog schema. It is evidence for
 * choosing lazy rebuilds, file copies or clones; it is not a persistent cache.
 */

$root = dirname(__DIR__, 2);
$work = $root . '/.temp/provisioning-benchmark';
if (!is_dir($work) && !mkdir($work, 0o777, true) && !is_dir($work)) {
    throw new RuntimeException('Cannot create benchmark workspace');
}

$measure = static function (int $iterations, callable $operation): float {
    $samples = [];
    for ($i = 0; $i < $iterations; $i++) {
        $start = hrtime(true);
        $cleanup = $operation($i);
        $samples[] = (hrtime(true) - $start) / 1_000_000;
        if (is_callable($cleanup)) {
            $cleanup();
        }
    }
    sort($samples);
    return $samples[intdiv(count($samples), 2)];
};

$sqliteSchema = BlogSchema::sqlite();
$sqliteConnect = static function (string $path): PDO {
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    return $pdo;
};

foreach (glob($work . '/*.sqlite') ?: [] as $file) {
    unlink($file);
}

$results = [];
$results['sqlite file rebuild'] = $measure(25, static function (int $i) use ($work, $sqliteSchema, $sqliteConnect): callable {
    $path = $work . '/rebuild-' . $i . '.sqlite';
    $pdo = $sqliteConnect($path);
    SchemaBuilder::build($pdo, $sqliteSchema);
    $pdo = null;
    return static fn() => unlink($path);
});
$results['sqlite memory rebuild'] = $measure(25, static function () use ($sqliteSchema): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    SchemaBuilder::build($pdo, $sqliteSchema);
    $pdo = null;
});

$baseline = $work . '/baseline.sqlite';
if (is_file($baseline)) {
    unlink($baseline);
}
$pdo = $sqliteConnect($baseline);
SchemaBuilder::build($pdo, $sqliteSchema);
$pdo = null;
$results['sqlite copy baseline'] = $measure(100, static function (int $i) use ($work, $baseline): callable {
    $target = $work . '/copy-' . $i . '.sqlite';
    copy($baseline, $target);
    $pdo = new PDO('sqlite:' . $target);
    $pdo = null;
    return static fn() => unlink($target);
});

echo "SQLite medians ({$sqliteSchema->preparedFingerprint})\n";
foreach ($results as $label => $milliseconds) {
    printf(" - %-24s %.3f ms\n", $label, $milliseconds);
}

if (!PostgresServer::configured()) {
    echo "PostgreSQL skipped: set KALY_DB_TEST_DSN/USER/PASSWORD for a disposable server\n";
    exit(0);
}

$serverDsn = PostgresServer::dsn();
PostgresServer::assertDisposable($serverDsn);
$pgSchema = BlogSchema::postgres();
$ident = static fn(string $identifier): string => '"' . str_replace('"', '""', $identifier) . '"';
$drop = static function (string $database) use ($serverDsn, $ident): void {
    $admin = PostgresServer::connect($serverDsn);
    $admin->exec('DROP DATABASE IF EXISTS ' . $ident($database));
    $admin = null;
};
$create = static function (string $database) use ($serverDsn, $ident): void {
    $admin = PostgresServer::connect($serverDsn);
    $admin->exec('CREATE DATABASE ' . $ident($database));
    $admin = null;
};

$pgResults = [];
for ($i = 0; $i < 10; $i++) {
    $drop('kalybench_direct_' . $i);
    $drop('kalybench_clone_' . $i);
}
$pgResults['postgresql create+direct DDL build'] = $measure(10, static function (int $i) use ($serverDsn, $pgSchema, $create, $drop): callable {
    $name = 'kalybench_direct_' . $i;
    $create($name);
    $pdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $name));
    SchemaBuilder::build($pdo, $pgSchema);
    $pdo = null;
    return static fn() => $drop($name);
});

$template = 'kalybench_template';
$drop($template);
$create($template);
$templatePdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $template));
SchemaBuilder::build($templatePdo, $pgSchema);
$templatePdo = null;

$pgResults['postgresql CREATE DATABASE TEMPLATE'] = $measure(10, static function (int $i) use ($serverDsn, $template, $ident, $drop): callable {
    $name = 'kalybench_clone_' . $i;
    $admin = PostgresServer::connect($serverDsn);
    $admin->exec('CREATE DATABASE ' . $ident($name) . ' TEMPLATE ' . $ident($template));
    $admin = null;
    return static fn() => $drop($name);
});

$resetDb = 'kalybench_reset';
$drop($resetDb);
$create($resetDb);
$resetPdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $resetDb));
SchemaBuilder::build($resetPdo, $pgSchema);
$pgResults['postgresql committed reset fixtures'] = $measure(25, static function () use ($resetPdo): void {
    $resetPdo->exec("INSERT INTO posts (author_id, slug, title, updated_at) VALUES (1, 'bench-' || gen_random_uuid()::text, 'Bench', now())");
    PostgresSchemaReset::restore($resetPdo);
});
$resetPdo = null;
$drop($resetDb);
$drop($template);

echo "PostgreSQL medians ({$pgSchema->preparedFingerprint})\n";
foreach ($pgResults as $label => $milliseconds) {
    printf(" - %-36s %.3f ms\n", $label, $milliseconds);
}
