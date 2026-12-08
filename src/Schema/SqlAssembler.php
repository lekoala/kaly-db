<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

use RuntimeException;

use function file_get_contents;
use function glob;
use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function sort;
use function strlen;

use const SORT_STRING;

/**
 * @internal Deterministically assembles catalogued SQL without parsing it.
 */
final readonly class SqlAssembler
{
    private const string SCHEMA_FINGERPRINT_SEED = "kaly-db-schema-v1\0";
    private const string PREPARED_FINGERPRINT_SEED = "kaly-db-prepared-v1\0";

    public static function assemble(Catalog $catalog): AssembledSchema
    {
        $sources = self::expandSources($catalog);
        $fixtures = self::resolveFixtures($catalog);
        $schemaPaths = [];
        foreach ($sources as $source) {
            $schemaPaths[$source->path] = true;
        }
        foreach ($fixtures as $fixture) {
            if (isset($schemaPaths[$fixture->path])) {
                throw new RuntimeException('Catalog SQL file cannot be both source and fixture: ' . $fixture->path);
            }
        }
        self::validateTableSources($catalog, $sources);

        $schemaSql = self::concatenate($sources);
        $fixturesSql = self::concatenate($fixtures);
        $schemaFingerprint = self::fingerprint(self::SCHEMA_FINGERPRINT_SEED . $catalog->driver . "\0", $sources);
        $preparedFingerprint = self::fingerprint(self::PREPARED_FINGERPRINT_SEED . $schemaFingerprint . "\0", $fixtures);

        return new AssembledSchema(
            driver: $catalog->driver,
            sources: $sources,
            fixtures: $fixtures,
            schemaSql: $schemaSql,
            fixturesSql: $fixturesSql,
            schemaFingerprint: $schemaFingerprint,
            preparedFingerprint: $preparedFingerprint,
        );
    }

    /**
     * @return list<SqlSource>
     */
    private static function expandSources(Catalog $catalog): array
    {
        $sources = [];
        foreach ($catalog->sources as $entry) {
            $matches = CatalogPath::isGlob($entry) ? (glob($catalog->basePath . DIRECTORY_SEPARATOR . $entry) ?: []) : [$entry];
            if (CatalogPath::isGlob($entry)) {
                sort($matches, SORT_STRING);
            }
            if ($matches === []) {
                throw new RuntimeException('Catalog source pattern matched no file: ' . $entry);
            }

            foreach ($matches as $match) {
                $resolved = CatalogPath::isGlob($entry)
                    ? CatalogPath::resolveMatchedFile($catalog->basePath, $match, 'sources')
                    : CatalogPath::resolveFile($catalog->basePath, $match, 'sources');
                $relative = CatalogPath::relative($catalog->basePath, $resolved);
                if (isset($sources[$relative])) {
                    throw new RuntimeException('Catalog source file is assembled more than once: ' . $relative);
                }
                $sources[$relative] = self::source($resolved, $relative);
            }
        }

        return array_values($sources);
    }

    /**
     * @return list<SqlSource>
     */
    private static function resolveFixtures(Catalog $catalog): array
    {
        $fixtures = [];
        foreach ($catalog->fixtures as $fixture) {
            $resolved = CatalogPath::resolveFile($catalog->basePath, $fixture, 'fixtures');
            $relative = CatalogPath::relative($catalog->basePath, $resolved);
            if (isset($fixtures[$relative])) {
                throw new RuntimeException('Catalog fixture file is assembled more than once: ' . $relative);
            }
            $fixtures[$relative] = self::source($resolved, $relative);
        }

        return array_values($fixtures);
    }

    /**
     * @param list<SqlSource> $sources
     */
    private static function validateTableSources(Catalog $catalog, array $sources): void
    {
        $covered = [];
        foreach ($sources as $source) {
            $covered[$source->path] = true;
        }

        foreach ($catalog->tables as $table => $definition) {
            $resolved = CatalogPath::resolveFile($catalog->basePath, $definition->source, "tables.$table.source");
            $relative = CatalogPath::relative($catalog->basePath, $resolved);
            if (!isset($covered[$relative])) {
                throw new RuntimeException("Catalog table $table source is not part of sources: $relative");
            }
        }
    }

    private static function source(string $resolved, string $relative): SqlSource
    {
        $sql = file_get_contents($resolved);
        if ($sql === false) {
            throw new RuntimeException('Cannot read SQL source: ' . $relative);
        }

        return new SqlSource($relative, $sql, hash('sha256', $sql));
    }

    /**
     * The SQL bytes are preserved. A newline is only used as a deterministic file boundary.
     * @param list<SqlSource> $sources
     */
    private static function concatenate(array $sources): string
    {
        $documents = [];
        foreach ($sources as $source) {
            $documents[] = $source->sql;
        }

        return implode("\n", $documents);
    }

    /**
     * @param list<SqlSource> $sources
     */
    private static function fingerprint(string $seed, array $sources): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, $seed);
        foreach ($sources as $source) {
            hash_update($hash, $source->path . "\0" . strlen($source->sql) . "\0" . $source->sql . "\0");
        }

        return hash_final($hash);
    }
}
