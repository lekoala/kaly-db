#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Tests\SchemaBlog\BlogSchema;
use Kaly\Db\Tests\SchemaBlog\PostgresServer;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Creates one PostgreSQL template from the native assembled SQL, executes the
 * schema-blog suite with per-worker CREATE DATABASE TEMPLATE clones, then drops
 * the template. No persistent inter-run cache is involved.
 */

$serverDsn = PostgresServer::dsn();
PostgresServer::assertDisposable($serverDsn);
$template = 'kalyblog_tpl_' . bin2hex(random_bytes(6));
$workers = getenv('KALY_DB_TEST_WORKERS') ?: '2';
$ident = static fn(string $identifier): string => '"' . str_replace('"', '""', $identifier) . '"';
$created = false;

$runSuite = static function () use ($serverDsn, $template, $workers, $ident, &$created): int {
    $admin = PostgresServer::connect($serverDsn);
    try {
        $result = $admin->exec('CREATE DATABASE ' . $ident($template));
        if ($result === false) {
            throw new RuntimeException('PostgreSQL template creation returned false');
        }
        $created = true;
    } finally {
        $admin = null;
    }

    $templateDsn = PostgresServer::dsnWithDatabase($serverDsn, $template);
    $templatePdo = PostgresServer::connect($templateDsn);
    $schema = BlogSchema::postgres();
    SchemaBuilder::build($templatePdo, $schema);
    $templatePdo = null;

    fwrite(STDOUT, "PostgreSQL template {$template} prepared ({$schema->preparedFingerprint})\n");

    putenv('KALY_DB_TEST_PG_TEMPLATE=' . $template);
    try {
        $command = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(dirname(__DIR__) . '/vendor/bin/kaly-tests')
            . ' --tests=tests/schema-blog'
            . ' --workers=' . escapeshellarg((string) $workers);
        $exitCode = 1;
        passthru($command, $exitCode);
        return $exitCode;
    } finally {
        putenv('KALY_DB_TEST_PG_TEMPLATE');
    }
};

$exitCode = 1;
$failure = null;
try {
    $exitCode = $runSuite();
} catch (Throwable $error) {
    $failure = $error;
}

$cleanupFailure = null;
if ($created) {
    try {
        $admin = PostgresServer::connect($serverDsn);
        try {
            $statement = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
            $statement->execute([$template]);
            $admin->exec('DROP DATABASE IF EXISTS ' . $ident($template));
        } finally {
            $admin = null;
        }
    } catch (Throwable $error) {
        $cleanupFailure = $error;
    }
}

if ($cleanupFailure !== null) {
    if ($failure !== null) {
        throw new RuntimeException(
            'PostgreSQL template cleanup failed after the initial error: ' . $cleanupFailure->getMessage(),
            0,
            $failure,
        );
    }
    throw $cleanupFailure;
}
if ($failure !== null) {
    throw $failure;
}

exit($exitCode);
