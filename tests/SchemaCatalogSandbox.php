<?php

declare(strict_types=1);

namespace Kaly\Db\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

final class SchemaCatalogSandbox
{
    private function __construct(
        public readonly string $path,
    ) {}

    public static function create(): self
    {
        $path = sys_get_temp_dir() . '/kaly-db-catalog-' . bin2hex(random_bytes(6));
        if (!mkdir($path, 0o777, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create temporary catalog directory');
        }

        return new self($path);
    }

    public function write(string $relative, string $contents): void
    {
        $path = $this->path . '/' . $relative;
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create temporary directory: ' . $directory);
        }
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write temporary file: ' . $path);
        }
    }

    public function destroy(): void
    {
        if (!is_dir($this->path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->path);
    }
}
