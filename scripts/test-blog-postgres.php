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
$admin = PostgresServer::connect($serverDsn);
$admin->exec('DROP DATABASE IF EXISTS ' . $ident($template));
$admin->exec('CREATE DATABASE ' . $ident($template));
$admin = null;

$templateDsn = PostgresServer::dsnWithDatabase($serverDsn, $template);
$templatePdo = PostgresServer::connect($templateDsn);
$schema = BlogSchema::postgres();
SchemaBuilder::build($templatePdo, $schema);
$templatePdo = null;

fwrite(STDOUT, "PostgreSQL template {$template} prepared ({$schema->preparedFingerprint})\n");

$exitCode = 1;
try {
    putenv('KALY_DB_TEST_PG_TEMPLATE=' . $template);
    $command = escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg(dirname(__DIR__) . '/vendor/bin/kaly-tests')
        . ' --tests=tests/schema-blog'
        . ' --workers=' . escapeshellarg((string) $workers);
    passthru($command, $exitCode);
} finally {
    putenv('KALY_DB_TEST_PG_TEMPLATE');
    $admin = PostgresServer::connect($serverDsn);
    $admin->exec('DROP DATABASE IF EXISTS ' . $ident($template));
    $admin = null;
}

exit($exitCode);
