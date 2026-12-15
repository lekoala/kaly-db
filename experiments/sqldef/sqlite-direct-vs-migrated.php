#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SchemaInventory;
use Kaly\Db\Tests\SchemaBlog\BlogSchema;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * Compares a SQLite database built directly from assembled native DDL with an
 * empty database migrated by sqlite3def. The sqlite3def empty diff is reported,
 * but the verdict also uses native catalog inventories and behavioral constraints.
 */

$root = dirname(__DIR__, 2);
$binary = getenv('SQLITE3DEF') ?: $root . '/.temp/sqldef/3.11.31/sqlite3def';
if (!is_file($binary)) {
    fwrite(STDERR, "sqlite3def not found; run experiments/sqldef/fetch-sqldef.sh or set SQLITE3DEF\n");
    exit(2);
}

$work = $root . '/.temp/sqldef-sqlite-comparison';
if (!is_dir($work) && !mkdir($work, 0o777, true) && !is_dir($work)) {
    throw new RuntimeException('Cannot create comparison workspace');
}
foreach (['direct.sqlite', 'migrated.sqlite', 'schema.sql'] as $file) {
    @unlink($work . '/' . $file);
}

$schema = BlogSchema::sqlite();
file_put_contents($work . '/schema.sql', $schema->schemaSql);

$connect = static function (string $path): PDO {
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    return $pdo;
};

$directPdo = $connect($work . '/direct.sqlite');
SchemaBuilder::build($directPdo, $schema);
$direct = SchemaInventory::introspect($directPdo);
$directPdo = null;

$applyOutput = [];
$applyExit = (static function () use ($binary, $work, &$applyOutput): int {
    exec(
        escapeshellarg($binary) . ' ' . escapeshellarg($work . '/migrated.sqlite')
            . ' --file ' . escapeshellarg($work . '/schema.sql') . ' --apply 2>&1',
        $applyOutput,
        $exitCode,
    );
    return $exitCode;
})();
if ($applyExit !== 0) {
    fwrite(STDERR, "sqlite3def apply failed:\n" . implode("\n", $applyOutput) . "\n");
    exit($applyExit);
}

$migratedPdo = $connect($work . '/migrated.sqlite');
$migratedPdo->exec($schema->fixturesSql);
$migrated = SchemaInventory::introspect($migratedPdo);

$checkOutput = [];
exec(
    escapeshellarg($binary) . ' ' . escapeshellarg($work . '/migrated.sqlite')
        . ' --file ' . escapeshellarg($work . '/schema.sql') . ' --check 2>&1',
    $checkOutput,
    $checkExit,
);

$behavior = [];
foreach (['direct', 'migrated'] as $name) {
    $pdo = $connect($work . '/' . $name . '.sqlite');
    foreach ([
        'invalid status' => "INSERT INTO posts (id, author_id, slug, title, status, last_edited_at) VALUES (90, 1, 'bad-status', 'Bad', 'unknown', 'now')",
        'invalid author' => "INSERT INTO posts (id, author_id, slug, title, status, last_edited_at) VALUES (91, 999, 'bad-author', 'Bad', 'draft', 'now')",
    ] as $label => $sql) {
        try {
            $pdo->exec($sql);
            $behavior[] = "$name $label: NOT REJECTED";
        } catch (PDOException) {
            $behavior[] = "$name $label: rejected";
        }
    }
    $pdo = null;
}

$differences = SchemaInventory::differences($direct, $migrated);

echo 'schema fingerprint:  ' . $schema->schemaFingerprint . "\n";
echo 'prepared fingerprint: ' . $schema->preparedFingerprint . "\n";
echo 'direct inventory:    ' . $direct->fingerprint() . "\n";
echo 'migrated inventory:  ' . $migrated->fingerprint() . "\n";
echo 'sqlite3def check:    exit ' . $checkExit . ' — ' . implode(' / ', $checkOutput) . "\n";
echo "behavioral constraints:\n - " . implode("\n - ", $behavior) . "\n";
echo 'inventory differences: ' . count($differences) . "\n";
foreach ($differences as $difference) {
    echo ' - ' . $difference . "\n";
}

exit($differences === [] && $checkExit === 0 && !str_contains(implode("\n", $behavior), 'NOT REJECTED') ? 0 : 1);
