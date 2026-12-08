<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use Kaly\Db\Database;
use Kaly\Db\Schema\SchemaBuilder;
use PDO;
use RuntimeException;
use Throwable;

use function getenv;
use function hash;
use function is_string;
use function str_replace;
use function substr;

/**
 * One disposable PostgreSQL database owned by a kaly-tests worker. The caller
 * controls whether it is cloned from a prepared external template or rebuilt
 * lazily from the assembled native SQL.
 */
final class PostgresWorkerDatabase
{
    private ?PDO $pdo;
    private ?Database $db;

    private function __construct(
        public readonly string $name,
        PDO $pdo,
        public readonly string $preparedFingerprint,
    ) {
        $this->pdo = $pdo;
        $this->db = new Database($pdo);
    }

    public static function create(string $runId, int $workerId): self
    {
        $serverDsn = PostgresServer::dsn();
        PostgresServer::assertDisposable($serverDsn);
        $schema = BlogSchema::postgres();
        $name = 'kalyblog_' . substr(hash('sha256', $runId), 0, 12) . '_w' . $workerId;
        $template = getenv('KALY_DB_TEST_PG_TEMPLATE');
        $template = is_string($template) && $template !== '' ? $template : null;

        $created = false;
        $admin = PostgresServer::connect($serverDsn);
        try {
            $result = $template !== null
                ? $admin->exec('CREATE DATABASE ' . self::ident($name) . ' TEMPLATE ' . self::ident($template))
                : $admin->exec('CREATE DATABASE ' . self::ident($name));
            $created = true;
            if ($result === false) {
                throw new RuntimeException('PostgreSQL worker database creation returned false');
            }
        } catch (Throwable $error) {
            if ($created) {
                self::dropAfterFailure($name, $error);
            }
            throw $error;
        } finally {
            $admin = null;
        }

        try {
            $dsn = PostgresServer::dsnWithDatabase($serverDsn, $name);
            $pdo = PostgresServer::connect($dsn);
            if ($template === null) {
                SchemaBuilder::build($pdo, $schema);
            }

            return new self($name, $pdo, $schema->preparedFingerprint);
        } catch (Throwable $error) {
            self::dropAfterFailure($name, $error);
        }
    }

    public function db(): Database
    {
        if ($this->db === null) {
            throw new RuntimeException('PostgreSQL worker database is already released');
        }

        return $this->db;
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new RuntimeException('PostgreSQL worker database is already released');
        }

        return $this->pdo;
    }

    public function release(): void
    {
        $this->db = null;
        $this->pdo = null;
        self::drop($this->name);
    }

    private static function dropAfterFailure(string $name, Throwable $error): never
    {
        try {
            self::drop($name);
        } catch (Throwable $cleanupError) {
            throw new RuntimeException(
                'PostgreSQL worker database cleanup failed after acquisition error: ' . $cleanupError->getMessage(),
                0,
                $error,
            );
        }
        throw $error;
    }

    private static function drop(string $name): void
    {
        $dsn = PostgresServer::dsn();
        $admin = PostgresServer::connect($dsn);
        try {
            self::terminateConnections($admin, $name);
            $admin->exec('DROP DATABASE IF EXISTS ' . self::ident($name));
        } finally {
            $admin = null;
        }
    }

    private static function terminateConnections(PDO $pdo, string $database): void
    {
        $statement = $pdo->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()');
        $statement->execute([$database]);
    }

    private static function ident(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
