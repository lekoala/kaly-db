#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SchemaInventory;
use Kaly\Db\Tests\SchemaBlog\BlogSchema;
use Kaly\Db\Tests\SchemaBlog\PostgresServer;
use Kaly\Db\Tests\SchemaBlog\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * Compares a PostgreSQL database built directly from assembled native DDL with
 * an empty database migrated by psqldef. The psqldef empty diff is reported,
 * but the verdict also uses native catalogs and behavioral constraints.
 */

$root = dirname(__DIR__, 2);
$binary = getenv('PSQLDEF') ?: $root . '/.temp/sqldef/3.11.31/psqldef';
if (!is_file($binary)) {
    fwrite(STDERR, "psqldef not found; run experiments/sqldef/fetch-sqldef.sh or set PSQLDEF\n");
    exit(2);
}

$serverDsn = PostgresServer::dsn();
PostgresServer::assertDisposable($serverDsn);
$part = static function (string $key, string $default) use ($serverDsn): string {
    $matches = [];
    return preg_match('/(?:^|[;:])' . preg_quote($key, '/') . '=([^;]+)/', $serverDsn, $matches) === 1
        ? $matches[1]
        : $default;
};
$host = $part('host', '127.0.0.1');
$port = $part('port', '5432');
$user = getenv('KALY_DB_TEST_USER') ?: 'postgres';
$password = getenv('KALY_DB_TEST_PASSWORD') ?: '';
$ident = static fn(string $identifier): string => '"' . str_replace('"', '""', $identifier) . '"';
$suffix = bin2hex(random_bytes(4));
$directName = 'kaly_test_direct_cmp_' . $suffix;
$migratedName = 'kaly_test_migrated_cmp_' . $suffix;

$schema = BlogSchema::postgres();
$schemaFile = $root . '/.temp/psqldef-comparison-schema.sql';
file_put_contents($schemaFile, $schema->schemaSql);

$exitCode = 2;
try {
    $admin = PostgresServer::connect($serverDsn);
    foreach ([$directName, $migratedName] as $database) {
        $admin->exec('CREATE DATABASE ' . $ident($database));
    }
    $admin = null;

    $directPdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $directName));
    SchemaBuilder::build($directPdo, $schema);
    $direct = SchemaInventory::introspect($directPdo);

    $command = escapeshellarg($binary) . ' ' . escapeshellarg($migratedName)
        . ' -h ' . escapeshellarg($host)
        . ' -p ' . escapeshellarg($port)
        . ' -U ' . escapeshellarg($user)
        . ' --config-inline ' . escapeshellarg('legacy_ignore_quotes: false')
        . ' --file ' . escapeshellarg($schemaFile);
    [$applyExit, $applyOutput] = Process::run($command . ' --apply --enable-drop', ['PGPASSWORD' => $password]);
    if ($applyExit !== 0) {
        fwrite(STDERR, "psqldef apply failed:\n" . implode("\n", $applyOutput) . "\n");
        $exitCode = $applyExit;
    } else {
        $migratedPdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $migratedName));
        $migratedPdo->exec($schema->fixturesSql);
        $migrated = SchemaInventory::introspect($migratedPdo);

        [$checkExit, $checkOutput] = Process::run($command . ' --check --enable-drop', ['PGPASSWORD' => $password]);

        $behavior = [];
        foreach (['direct' => $directPdo, 'migrated' => $migratedPdo] as $name => $pdo) {
            $matches = $pdo->query("SELECT count(*) FROM posts WHERE slug = 'hello-kaly' AND search @@ plainto_tsquery('english', 'kaly')")->fetchColumn();
            $behavior[] = "$name generated search matches: " . (int) $matches;
            try {
                $pdo->exec("INSERT INTO posts (author_id, slug, title, status, last_edited_at) VALUES (1, 'bad-status', 'Bad', 'unknown', now())");
                $behavior[] = "$name invalid enum: NOT REJECTED";
            } catch (PDOException) {
                $behavior[] = "$name invalid enum: rejected";
            }
        }

        $differences = SchemaInventory::differences($direct, $migrated);

        echo 'schema fingerprint:  ' . $schema->schemaFingerprint . "\n";
        echo 'prepared fingerprint: ' . $schema->preparedFingerprint . "\n";
        echo 'direct inventory:    ' . $direct->fingerprint() . "\n";
        echo 'migrated inventory:  ' . $migrated->fingerprint() . "\n";
        echo 'psqldef check:       exit ' . $checkExit . ' — ' . implode(' / ', $checkOutput) . "\n";
        echo "behavioral constraints:\n - " . implode("\n - ", $behavior) . "\n";
        echo 'inventory differences: ' . count($differences) . "\n";
        foreach ($differences as $difference) {
            echo ' - ' . $difference . "\n";
        }

        $behaviorOutput = implode("\n", $behavior);
        $validBehavior = substr_count($behaviorOutput, 'matches: 1') === 2 && !str_contains($behaviorOutput, 'NOT REJECTED');
        $exitCode = $differences === [] && $checkExit === 0 && $validBehavior ? 0 : 1;
    }
} finally {
    $admin = PostgresServer::connect($serverDsn);
    foreach ([$directName, $migratedName] as $database) {
        $statement = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
        $statement->execute([$database]);
        $admin->exec('DROP DATABASE IF EXISTS ' . $ident($database));
    }
    $admin = null;
}
exit($exitCode);
