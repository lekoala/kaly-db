<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

/**
 * @internal Schema tooling is experimental and outside the runtime compatibility promise.
 */
final readonly class Catalog
{
    public const int VERSION = 1;

    /**
     * @param list<string> $sources Ordered SQL source files or glob patterns.
     * @param list<string> $fixtures Ordered fixture SQL files.
     * @param array<string,CatalogTable> $tables
     * @param array<array-key,mixed> $metadata
     */
    public function __construct(
        public string $path,
        public string $basePath,
        public int $version,
        public string $driver,
        public array $sources,
        public array $fixtures,
        public array $tables,
        public array $metadata,
    ) {}
}
