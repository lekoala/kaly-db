<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

/**
 * @internal Deterministic SQL documents assembled from a catalog.
 */
final readonly class AssembledSchema
{
    /**
     * @param list<SqlSource> $sources
     * @param list<SqlSource> $fixtures
     */
    public function __construct(
        public string $driver,
        public array $sources,
        public array $fixtures,
        public string $schemaSql,
        public string $fixturesSql,
        public string $schemaFingerprint,
        public string $preparedFingerprint,
    ) {}
}
