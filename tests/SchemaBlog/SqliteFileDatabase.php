<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use Kaly\Db\Database;
use PDO;
use RuntimeException;

use function bin2hex;
use function copy;
use function random_bytes;
use function unlink;

/**
 * A per-case SQLite copy. The file is discarded at cleanup, so committed writes
 * can be observed through a second connection without resetting fixture rows.
 */
abstract class SqliteFileDatabase
{
    private ?PDO $pdo = null;
    private ?Database $db = null;
    public readonly string $path;

    public function __construct(SqliteBaseline $baseline)
    {
        $this->path = $baseline->directory . '/case-' . bin2hex(random_bytes(6)) . '.sqlite';
        if (!copy($baseline->path, $this->path)) {
            throw new RuntimeException('Cannot copy SQLite baseline');
        }

        try {
            $this->pdo = new PDO('sqlite:' . $this->path);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->db = new Database($this->pdo);
        } catch (\Throwable $error) {
            $this->pdo = null;
            $this->db = null;
            @unlink($this->path);
            throw $error;
        }
    }

    public function db(): Database
    {
        if ($this->db === null) {
            throw new RuntimeException('SQLite test database is already released');
        }

        return $this->db;
    }

    protected function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new RuntimeException('SQLite test database is already released');
        }

        return $this->pdo;
    }

    public function release(): void
    {
        $this->db = null;
        $this->pdo = null;
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}
