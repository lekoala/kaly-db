<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use FilesystemIterator;
use Kaly\Db\Schema\SchemaBuilder;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function dirname;
use function is_dir;
use function mkdir;
use function preg_replace;
use function rmdir;
use function strtolower;
use function unlink;

/**
 * Lazily prepared SQLite baseline owned by one kaly-tests worker.
 */
final class SqliteBaseline
{
    private function __construct(
        public readonly string $directory,
        public readonly string $path,
        public readonly string $preparedFingerprint,
    ) {}

    public static function create(string $runId, int $workerId): self
    {
        $safeRun = preg_replace('/[^a-z0-9_]/', '_', strtolower($runId));
        $directory = dirname(__DIR__, 2) . '/.temp/blog-sqlite-' . $safeRun . '-w' . $workerId;
        if (is_dir($directory)) {
            throw new RuntimeException('SQLite baseline directory already exists: ' . $directory);
        }
        if (!mkdir($directory, 0o700, true)) {
            throw new RuntimeException('Cannot create owned SQLite baseline directory: ' . $directory);
        }

        $path = $directory . '/baseline.sqlite';
        try {
            $schema = BlogSchema::sqlite();
            $pdo = new PDO('sqlite:' . $path);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA foreign_keys = ON');
            SchemaBuilder::build($pdo, $schema);
            $pdo = null;

            return new self($directory, $path, $schema->preparedFingerprint);
        } catch (\Throwable $error) {
            try {
                self::removeDirectory($directory);
            } catch (\Throwable $cleanupError) {
                throw new RuntimeException(
                    'SQLite baseline cleanup failed after acquisition error: ' . $cleanupError->getMessage(),
                    0,
                    $error,
                );
            }
            throw $error;
        }
    }

    public function release(): void
    {
        self::removeDirectory($this->directory);
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            throw new RuntimeException('SQLite baseline directory is missing during cleanup: ' . $directory);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                if (!rmdir($item->getPathname())) {
                    throw new RuntimeException('Cannot remove SQLite baseline directory entry: ' . $item->getPathname());
                }
            } elseif (!unlink($item->getPathname())) {
                throw new RuntimeException('Cannot remove SQLite baseline file: ' . $item->getPathname());
            }
        }
        if (!rmdir($directory)) {
            throw new RuntimeException('Cannot remove SQLite baseline directory: ' . $directory);
        }
    }
}
