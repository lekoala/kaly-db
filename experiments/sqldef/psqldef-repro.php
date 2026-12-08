#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Tests\SchemaBlog\PostgresServer;
use Kaly\Db\Tests\SchemaBlog\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * Minimal psqldef evidence harness. It checks exclusion-constraint idempotency
 * and whether --export preserves a stored generated column. A clean diff alone
 * is not treated as proof of correctness.
 */

$root = dirname(__DIR__, 2);
$binary = getenv('PSQLDEF') ?: $root . '/.temp/sqldef/3.11.31/psqldef';
if (!is_file($binary)) {
    fwrite(STDERR, "psqldef not found; run experiments/sqldef/fetch-sqldef.sh or set PSQLDEF\n");
    exit(2);
}

$serverDsn = PostgresServer::dsn();
PostgresServer::assertDisposable($serverDsn);
$database = 'kaly_test_psqldef_repro_' . bin2hex(random_bytes(4));
$schemaFile = $root . '/experiments/sqldef/psqldef-repro.sql';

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
$run = static function (string $mode, ?bool $legacyIgnoreQuotes = null) use ($binary, $database, $host, $port, $user, $password, $schemaFile): array {
    $command = escapeshellarg($binary) . ' ' . escapeshellarg($database)
        . ' -h ' . escapeshellarg($host)
        . ' -p ' . escapeshellarg($port)
        . ' -U ' . escapeshellarg($user);
    if ($legacyIgnoreQuotes !== null) {
        $command .= ' --config-inline ' . escapeshellarg('legacy_ignore_quotes: ' . ($legacyIgnoreQuotes ? 'true' : 'false'));
    }
    if ($mode === 'export') {
        $command .= ' --export';
    } else {
        $command .= ' --file ' . escapeshellarg($schemaFile) . ' ' . $mode . ' --enable-drop';
    }

    [$exitCode, $output] = Process::run($command, ['PGPASSWORD' => $password]);
    return [$exitCode, implode("\n", $output)];
};

$reset = static function () use ($serverDsn, $ident, $database): void {
    $admin = PostgresServer::connect($serverDsn);
    $statement = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
    $statement->execute([$database]);
    $admin->exec('DROP DATABASE IF EXISTS ' . $ident($database));
    $admin->exec('CREATE DATABASE ' . $ident($database));
    $admin = null;
};
$sequence = static function (?bool $legacyIgnoreQuotes) use ($run): array {
    $exits = [];
    $outputs = [];
    for ($i = 0; $i < 3; $i++) {
        [$exits[], $outputs[]] = $run('--apply', $legacyIgnoreQuotes);
    }
    return [$exits, $outputs];
};
$churns = static function (array $outputs): bool {
    $apply2 = $outputs[1] ?? '';
    $apply3 = $outputs[2] ?? '';
    $dropThenAdd = str_contains($apply2, 'DROP CONSTRAINT') && str_contains($apply3, 'ADD CONSTRAINT');
    $addThenDrop = str_contains($apply2, 'ADD CONSTRAINT') && str_contains($apply3, 'DROP CONSTRAINT');
    return ($dropThenAdd || $addThenDrop) && str_contains($apply2 . $apply3, 'reservations_no_overlap');
};

$exitCode = 2;
try {
    $reset();
    [$defaultExits, $defaultOutputs] = $sequence(null);
    $defaultChurn = $churns($defaultOutputs);
    [$exportExit, $export] = $run('export', false);

    $reset();
    [$strictExits, $strictOutputs] = $sequence(false);
    $strictChurn = $churns($strictOutputs);

    $documents = '';
    if (preg_match('/CREATE TABLE public\.documents \(.*?\);/s', $export, $matches) === 1) {
        $documents = $matches[0];
    }
    $searchGenerated = preg_match('/search tsvector\s+GENERATED ALWAYS/', $documents) === 1;
    $generatedLoss = str_contains($documents, 'search tsvector') && !$searchGenerated;

    echo "psqldef version: " . trim((string) shell_exec(escapeshellarg($binary) . ' --version 2>/dev/null')) . "\n";
    echo 'apply exits legacy default: ' . implode('/', $defaultExits) . "\n";
    echo 'apply exits legacy_ignore_quotes false: ' . implode('/', $strictExits) . ", export exit: $exportExit\n";
    echo 'exclusion constraint churn (legacy default): ' . ($defaultChurn ? 'reproduced' : 'not reproduced') . "\n";
    echo 'exclusion constraint churn (legacy_ignore_quotes false): ' . ($strictChurn ? 'reproduced' : 'not reproduced') . "\n";
    echo 'generated column export loss: ' . ($generatedLoss ? 'reproduced' : 'not reproduced') . "\n";
    if ($generatedLoss) {
        echo "exported documents table:\n$documents\n";
    }
    if ($defaultChurn) {
        echo "legacy-default second apply:\n{$defaultOutputs[1]}\nthird apply:\n{$defaultOutputs[2]}\n";
    }

    // Exit 0 means the harness produced evidence for at least one current upstream limitation.
    $exitCode = $generatedLoss || $defaultChurn || $strictChurn ? 0 : 1;
} finally {
    $admin = PostgresServer::connect($serverDsn);
    $statement = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
    $statement->execute([$database]);
    $admin->exec('DROP DATABASE IF EXISTS ' . $ident($database));
    $admin = null;
}
exit($exitCode);
