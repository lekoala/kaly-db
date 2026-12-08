#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Tests\SchemaBlog\PostgresServer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * Reproduces the PostgreSQL pgschema 1.15.0 investigation boundary on a rich
 * schema: extensions must be provisioned separately, while exclusion
 * constraints converge once their prerequisite extension exists.
 */

$root = dirname(__DIR__, 2);
$binary = getenv('PGSCHEMA') ?: $root . '/.temp/pgschema/1.15.0/pgschema';
if (!is_file($binary)) {
    fwrite(STDERR, "pgschema not found; run experiments/pgschema/fetch-pgschema.sh or set PGSCHEMA\n");
    exit(2);
}

$serverDsn = PostgresServer::dsn();
PostgresServer::assertDisposable($serverDsn);
$part = static function (string $key, string $default) use ($serverDsn): string {
    $matches = [];
    return preg_match('/(?:^|;)' . preg_quote($key, '/') . '=([^;]+)/', $serverDsn, $matches) === 1
        ? $matches[1]
        : $default;
};
$host = $part('host', '127.0.0.1');
$port = $part('port', '5432');
$user = getenv('KALY_DB_TEST_USER') ?: 'postgres';
$password = getenv('KALY_DB_TEST_PASSWORD') ?: '';
$database = 'kaly_test_pgschema_cmp';
$ident = static fn(string $identifier): string => '"' . str_replace('"', '""', $identifier) . '"';

$admin = PostgresServer::connect($serverDsn);
$admin->exec('DROP DATABASE IF EXISTS ' . $ident($database));
$admin->exec('CREATE DATABASE ' . $ident($database));
$admin = null;

$baseCommand = 'PGPASSWORD=' . escapeshellarg($password) . ' ' . escapeshellarg($binary)
    . ' --host ' . escapeshellarg($host)
    . ' --port ' . escapeshellarg($port)
    . ' --user ' . escapeshellarg($user)
    . ' --db ' . escapeshellarg($database)
    . ' --sslmode disable --schema public --file ' . escapeshellarg($root . '/experiments/pgschema/rich-postgres.sql');

$run = static function (string $command, array &$output): int {
    $output = [];
    exec($command . ' 2>&1', $output, $exit);
    return $exit;
};

try {
    $beforeExtensionOutput = [];
    $applyOutput = [];
    $planOutput = [];
    $beforeExtensionExit = $run($baseCommand . ' apply --auto-approve --no-color', $beforeExtensionOutput);

    $pdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $database));
    $pdo->exec('CREATE EXTENSION IF NOT EXISTS btree_gist');
    $pdo = null;

    $applyExit = $run($baseCommand . ' apply --auto-approve --no-color', $applyOutput);
    $planExit = $run($baseCommand . ' plan --output-human stdout --no-color', $planOutput);

    $pdo = PostgresServer::connect(PostgresServer::dsnWithDatabase($serverDsn, $database));
    $exclusionCount = (int) $pdo->query("SELECT count(*) FROM pg_constraint WHERE conname = 'posts_no_overlap' AND contype = 'x'")->fetchColumn();
    $generated = $pdo->query("SELECT attgenerated FROM pg_attribute JOIN pg_class ON pg_class.oid = attrelid WHERE relname = 'posts' AND attname = 'search'")->fetchColumn();

    echo "pgschema version: 1.15.0\n";
    echo 'apply before extension provisioning: exit ' . $beforeExtensionExit . "\n";
    echo 'apply after extension provisioning:  exit ' . $applyExit . "\n";
    echo 'plan after apply:                    exit ' . $planExit . ' — ' . implode(' / ', array_slice($planOutput, 0, 3)) . "\n";
    echo 'exclusion constraint count:          ' . $exclusionCount . "\n";
    echo 'generated search column marker:      ' . var_export($generated, true) . "\n";
    if ($beforeExtensionExit !== 0) {
        echo "first apply error excerpt:\n - " . implode("\n - ", array_slice($beforeExtensionOutput, 0, 4)) . "\n";
    }

    $planText = implode("\n", $planOutput);
    $valid = $beforeExtensionExit !== 0
        && $applyExit === 0
        && $planExit === 0
        && str_contains($planText, 'No changes detected')
        && $exclusionCount === 1
        && $generated === 's';
    exit($valid ? 0 : 1);
} finally {
    $admin = PostgresServer::connect($serverDsn);
    $statement = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
    $statement->execute([$database]);
    $admin->exec('DROP DATABASE IF EXISTS ' . $ident($database));
}
