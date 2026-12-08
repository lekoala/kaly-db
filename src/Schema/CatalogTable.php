<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

/**
 * @internal Schema tooling is experimental and outside the runtime compatibility promise.
 */
final readonly class CatalogTable
{
    /**
     * @param array<array-key,mixed> $metadata
     */
    public function __construct(
        public string $source,
        public array $metadata,
    ) {}
}
