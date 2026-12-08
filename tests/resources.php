<?php

declare(strict_types=1);

use Kaly\Db\Tests\DatabaseFixture;
use Kaly\Db\Tests\SchemaBlog\PostgresCommittedCase;
use Kaly\Db\Tests\SchemaBlog\PostgresTransactionalCase;
use Kaly\Db\Tests\SchemaBlog\PostgresWorkerDatabase;
use Kaly\Db\Tests\SchemaBlog\SqliteBaseline;
use Kaly\Db\Tests\SchemaBlog\SqliteCommittedDatabase;
use Kaly\Db\Tests\SchemaBlog\SqliteTransactionalDatabase;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;

return ResourceDefinitions::create()
    ->factory(DatabaseFixture::class, DatabaseFixture::connect(...))
    ->factory(
        SqliteBaseline::class,
        static fn(WorkerContext $context): SqliteBaseline => SqliteBaseline::create($context->run->id, $context->id),
        static fn(SqliteBaseline $baseline) => $baseline->release(),
        Scope::Worker,
    )
    ->factory(
        SqliteCommittedDatabase::class,
        static fn(SqliteBaseline $baseline): SqliteCommittedDatabase => new SqliteCommittedDatabase($baseline),
        static fn(SqliteCommittedDatabase $database) => $database->release(),
    )
    ->factory(
        SqliteTransactionalDatabase::class,
        static fn(SqliteBaseline $baseline): SqliteTransactionalDatabase => new SqliteTransactionalDatabase($baseline),
        static fn(SqliteTransactionalDatabase $database) => $database->release(),
    )
    ->factory(
        PostgresWorkerDatabase::class,
        static fn(WorkerContext $context): PostgresWorkerDatabase => PostgresWorkerDatabase::create($context->run->id, $context->id),
        static fn(PostgresWorkerDatabase $database) => $database->release(),
        Scope::Worker,
    )
    ->factory(
        PostgresTransactionalCase::class,
        static fn(PostgresWorkerDatabase $worker): PostgresTransactionalCase => new PostgresTransactionalCase($worker),
        static fn(PostgresTransactionalCase $case) => $case->release(),
    )
    ->factory(
        PostgresCommittedCase::class,
        static fn(PostgresWorkerDatabase $worker): PostgresCommittedCase => new PostgresCommittedCase($worker),
        static fn(PostgresCommittedCase $case) => $case->release(),
    );
