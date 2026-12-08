<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

use function array_is_list;
use function array_unique;
use function count;
use function file_get_contents;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function realpath;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * @internal Loads the strict catalog envelope without interpreting SQL.
 */
final readonly class CatalogLoader
{
    private const array ALLOWED_ROOT = [
        '$schema' => true,
        'version' => true,
        'driver' => true,
        'sources' => true,
        'fixtures' => true,
        'tables' => true,
        'metadata' => true,
    ];

    public static function load(string $path): Catalog
    {
        $catalogPath = realpath($path);
        if ($catalogPath === false || !is_file($catalogPath) || !is_readable($catalogPath)) {
            throw new RuntimeException('Catalog is not a readable file: ' . $path);
        }

        $raw = file_get_contents($catalogPath);
        if ($raw === false) {
            throw new RuntimeException('Cannot read catalog: ' . $catalogPath);
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Catalog contains invalid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('Catalog root must be a JSON object');
        }

        foreach (get_object_vars($decoded) as $property => $_) {
            if (!isset(self::ALLOWED_ROOT[$property])) {
                throw new InvalidArgumentException('Unknown catalog property: ' . $property);
            }
        }

        if (!isset($decoded->version) || $decoded->version !== Catalog::VERSION) {
            throw new InvalidArgumentException('Catalog version must be 1');
        }
        if (!isset($decoded->driver) || !is_string($decoded->driver) || !in_array($decoded->driver, ['sqlite', 'pgsql', 'mysql'], true)) {
            throw new InvalidArgumentException('Catalog driver must be sqlite, pgsql or mysql');
        }

        $driver = $decoded->driver;
        $metadata = [];
        if (property_exists($decoded, 'metadata')) {
            if (!$decoded->metadata instanceof stdClass) {
                throw new InvalidArgumentException('Catalog metadata must be an object');
            }
            $metadata = self::normalizeObject($decoded->metadata);
        }
        $sources = self::stringList($decoded->sources ?? null, 'sources', true);
        $fixturesValue = property_exists($decoded, 'fixtures') ? $decoded->fixtures : [];
        if ($fixturesValue === null) {
            throw new InvalidArgumentException('Catalog fixtures must be an ordered array');
        }
        $fixtures = self::stringList($fixturesValue, 'fixtures', false);
        foreach ($sources as $source) {
            CatalogPath::assertRelative($source, 'sources');
        }
        foreach ($fixtures as $fixture) {
            CatalogPath::assertRelative($fixture, 'fixtures');
            if (CatalogPath::isGlob($fixture)) {
                throw new InvalidArgumentException('fixtures entries must be exact files, not globs: ' . $fixture);
            }
        }

        return new Catalog(
            path: $catalogPath,
            basePath: CatalogPath::catalogDirectory($catalogPath),
            version: Catalog::VERSION,
            driver: $driver,
            sources: $sources,
            fixtures: $fixtures,
            tables: self::tables($decoded),
            metadata: $metadata,
        );
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $field, bool $required): array
    {
        if ($value === null) {
            if ($required) {
                throw new InvalidArgumentException("Catalog requires $field");
            }
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException("Catalog $field must be an ordered array");
        }

        $strings = [];
        foreach ($value as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new InvalidArgumentException("Catalog $field entries must be non-empty strings");
            }
            $strings[] = $entry;
        }
        if (count($strings) !== count(array_unique($strings))) {
            throw new InvalidArgumentException("Catalog $field entries must be unique");
        }
        if ($required && $strings === []) {
            throw new InvalidArgumentException("Catalog $field must not be empty");
        }

        return $strings;
    }

    /**
     * @return array<string,CatalogTable>
     */
    private static function tables(stdClass $catalog): array
    {
        if (!property_exists($catalog, 'tables')) {
            return [];
        }
        if (!$catalog->tables instanceof stdClass) {
            throw new InvalidArgumentException('Catalog tables must be an object');
        }

        $tables = [];
        foreach (get_object_vars($catalog->tables) as $name => $definition) {
            if (!is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException('Catalog table names must be non-empty strings');
            }
            if (!$definition instanceof stdClass) {
                throw new InvalidArgumentException("Catalog table $name must be an object");
            }
            foreach (get_object_vars($definition) as $property => $_) {
                if (!in_array($property, ['source', 'metadata'], true)) {
                    throw new InvalidArgumentException("Unknown catalog table property: $name.$property");
                }
            }
            $source = $definition->source ?? null;
            if (!is_string($source) || trim($source) === '') {
                throw new InvalidArgumentException("Catalog table $name requires a string source");
            }
            CatalogPath::assertRelative($source, "tables.$name.source");
            if (CatalogPath::isGlob($source)) {
                throw new InvalidArgumentException("Catalog table $name source must be an exact file, not a glob");
            }
            $metadata = [];
            if (property_exists($definition, 'metadata')) {
                if (!$definition->metadata instanceof stdClass) {
                    throw new InvalidArgumentException("Catalog table $name metadata must be an object");
                }
                $metadata = self::normalizeObject($definition->metadata);
            }

            $tables[$name] = new CatalogTable(source: $source, metadata: $metadata);
        }

        return $tables;
    }

    /**
     * @return array<array-key,mixed>
     */
    private static function normalizeObject(stdClass $object): array
    {
        $result = [];
        foreach (get_object_vars($object) as $key => $value) {
            $result[$key] = self::normalizeValue($value);
        }

        return $result;
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return self::normalizeObject($value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $entry) {
                $result[$key] = self::normalizeValue($entry);
            }
            return $result;
        }

        return $value;
    }
}
