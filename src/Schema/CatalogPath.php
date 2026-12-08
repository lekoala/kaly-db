<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

use InvalidArgumentException;
use RuntimeException;

use function basename;
use function dirname;
use function explode;
use function is_file;
use function is_readable;
use function preg_match;
use function realpath;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * @internal Path rules shared by catalog loading and SQL assembly.
 */
final readonly class CatalogPath
{
    /**
     * Catalog paths are portable relative paths. They always use forward slashes,
     * including on Windows.
     */
    public static function assertRelative(string $path, string $field): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new InvalidArgumentException("$field must be a non-empty relative path");
        }
        if (str_contains($path, '\\')) {
            throw new InvalidArgumentException("$field must use forward slashes: $path");
        }
        if (str_starts_with($path, '/') || str_contains($path, '://') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            throw new InvalidArgumentException("$field must be relative to the catalog directory: $path");
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new InvalidArgumentException("$field contains an invalid path segment: $path");
            }
        }
    }

    public static function isGlob(string $path): bool
    {
        return strpbrk($path, '*?[') !== false;
    }

    /**
     * Resolve a file and every symlink in its path. The resolved file must stay
     * below the real catalog directory.
     */
    public static function resolveFile(string $basePath, string $path, string $field): string
    {
        self::assertRelative($path, $field);
        $root = realpath($basePath);
        $file = self::canonicalFile($basePath . DIRECTORY_SEPARATOR . $path);

        if ($root === false || $file === false || !is_file($file) || !is_readable($file)) {
            throw new RuntimeException("$field does not reference a readable file: $path");
        }
        if (!self::isWithin($root, $file)) {
            throw new RuntimeException("$field resolves outside the catalog directory: $path");
        }

        return $file;
    }

    /**
     * Resolve a path produced by glob(). Unlike catalog input, this value is
     * already filesystem-native and must not be reinterpreted as portable JSON.
     */
    public static function resolveMatchedFile(string $basePath, string $path, string $field): string
    {
        $root = realpath($basePath);
        $file = self::canonicalFile($path);

        if ($root === false || $file === false || !is_file($file) || !is_readable($file)) {
            throw new RuntimeException("$field does not reference a readable file: $path");
        }
        if (!self::isWithin($root, $file)) {
            throw new RuntimeException("$field resolves outside the catalog directory: $path");
        }

        return $file;
    }

    public static function relative(string $basePath, string $resolvedFile): string
    {
        $root = realpath($basePath);
        if ($root === false || !self::isWithin($root, $resolvedFile)) {
            throw new RuntimeException('Resolved file is outside the catalog directory: ' . $resolvedFile);
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', substr($resolvedFile, strlen($root) + 1));
    }

    public static function catalogDirectory(string $catalogFile): string
    {
        $root = realpath(dirname($catalogFile));
        if ($root === false) {
            throw new RuntimeException('Cannot resolve catalog directory: ' . dirname($catalogFile));
        }

        return $root;
    }

    /** @return string|false */
    private static function canonicalFile(string $path): string|false
    {
        $file = realpath($path);
        if ($file === false) {
            return false;
        }

        // Windows realpath() can preserve 8.3 short-name or slash-style input
        // after following a symlink. Canonicalizing the parent makes the result
        // comparable with the canonical catalog root on every platform.
        $directory = realpath(dirname($file));
        if ($directory === false) {
            return $file;
        }

        return $directory . DIRECTORY_SEPARATOR . basename($file);
    }

    private static function isWithin(string $root, string $file): bool
    {
        $root = self::normalizeFilesystemPath($root);
        $file = self::normalizeFilesystemPath($file);
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($file, $prefix);
    }

    private static function normalizeFilesystemPath(string $path): string
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return $path;
        }

        return strtolower(str_replace('/', '\\', $path));
    }
}
