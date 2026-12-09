#!/usr/bin/env php
<?php

declare(strict_types=1);

use Kaly\Db\Schema\Catalog;
use Kaly\Db\Schema\CatalogLoader;
use Kaly\Db\Schema\SchemaBuilder;
use Kaly\Db\Schema\SchemaInventory;
use Kaly\Db\Schema\SqlAssembler;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/**
 * DX-026 prototype: generate readonly row DTOs, Row-based mappers and an
 * application-owned Tables catalog from SQLite inventory facts plus explicit
 * catalog metadata hints. This is an experiment, not a supported generator API.
 */

$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$arguments = array_values(array_filter(array_slice($argv, 1), static fn(string $argument): bool => $argument !== '--check'));
$catalogPath = $arguments[0] ?? $root . '/examples/blog-schema/sqlite/catalog.json';
$outputDir = $arguments[1] ?? __DIR__ . '/generated';

$catalog = CatalogLoader::load($catalogPath);
if ($catalog->driver !== 'sqlite') {
    throw new RuntimeException('The DX-026 prototype currently requires a SQLite catalog');
}

$schema = SqlAssembler::assemble($catalog);
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
SchemaBuilder::build($pdo, $schema);
$inventory = SchemaInventory::introspect($pdo);

$files = generateFiles($catalog, $inventory);

if ($check) {
    $stale = [];
    foreach ($files as $name => $contents) {
        $path = $outputDir . '/' . $name;
        if (!is_file($path) || file_get_contents($path) !== $contents) {
            $stale[] = $name;
        }
    }
    foreach (glob($outputDir . '/*.php') ?: [] as $path) {
        if (!array_key_exists(basename($path), $files)) {
            $stale[] = basename($path) . ' (unexpected)';
        }
    }
    if ($stale !== []) {
        fwrite(STDERR, "Generated files are stale:\n - " . implode("\n - ", $stale) . "\n");
        exit(1);
    }
    echo "Generated files are up to date\n";
    exit(0);
}

if (!is_dir($outputDir) && !mkdir($outputDir, 0o777, true) && !is_dir($outputDir)) {
    throw new RuntimeException('Cannot create generated output directory');
}
foreach (glob($outputDir . '/*.php') ?: [] as $path) {
    unlink($path);
}
foreach ($files as $name => $contents) {
    file_put_contents($outputDir . '/' . $name, $contents);
    echo $outputDir . '/' . $name . "\n";
}

/** @return array<string,string> */
function generateFiles(Catalog $catalog, SchemaInventory $inventory): array
{
    $config = generationConfig($catalog);
    $files = [];
    $rowClasses = [];

    foreach ($config['tables'] as $tableName => $tableConfig) {
        if (!isset($inventory->tables[$tableName])) {
            throw new RuntimeException('Catalog table is missing from the SQLite inventory: ' . $tableName);
        }
        $class = $tableConfig['class'];
        if ($class === 'Tables') {
            throw new RuntimeException('A generated row class cannot be named Tables');
        }
        if (isset($rowClasses[$class])) {
            throw new RuntimeException('Duplicate generated row class: ' . $class);
        }
        $rowClasses[$class] = $tableName;
        $files[$class . '.php'] = generateRow($config['namespace'], $tableName, $inventory->tables[$tableName], $tableConfig);
    }

    $files['Tables.php'] = generateTables($config['namespace'], $rowClasses);
    ksort($files);

    return $files;
}

/** @return array{namespace:string,tables:array<string,array{class:string,columns:array<array-key,mixed>}>} */
function generationConfig(Catalog $catalog): array
{
    $rootPhp = $catalog->metadata['php'] ?? null;
    if (!is_array($rootPhp) || !is_string($rootPhp['namespace'] ?? null) || !validNamespace($rootPhp['namespace'])) {
        throw new RuntimeException('Catalog root metadata must contain php.namespace');
    }

    $tables = [];
    foreach ($catalog->tables as $tableName => $table) {
        $php = $table->metadata['php'] ?? null;
        if (!is_array($php) || !is_string($php['class'] ?? null) || !validClassName($php['class'])) {
            throw new RuntimeException('Table metadata must contain php.class for ' . $tableName);
        }
        $columns = $php['columns'] ?? null;
        if (!is_array($columns)) {
            throw new RuntimeException('Table metadata must contain php.columns for ' . $tableName);
        }
        $tables[$tableName] = ['class' => $php['class'], 'columns' => $columns];
    }

    return ['namespace' => $rootPhp['namespace'], 'tables' => $tables];
}

/**
 * @param array<string,mixed> $table
 * @param array{class:string,columns:array<array-key,mixed>} $config
 */
function generateRow(string $namespace, string $tableName, array $table, array $config): string
{
    $columns = $table['columns'] ?? null;
    $primaryKey = $table['primaryKey'] ?? null;
    if (!is_array($columns) || !is_array($primaryKey)) {
        throw new RuntimeException('Invalid SQLite inventory for ' . $tableName);
    }

    foreach (array_keys($config['columns']) as $hintedColumn) {
        if (!is_string($hintedColumn) || !array_key_exists($hintedColumn, $columns)) {
            throw new RuntimeException('PHP column hint does not exist in inventory table ' . $tableName);
        }
    }

    $imports = ['Kaly\\Db\\Row' => 'Row'];
    $constructor = [];
    $assignments = [];
    $paramDocs = [];
    $properties = [];

    foreach ($columns as $columnName => $column) {
        if (!is_string($columnName) || !is_array($column)) {
            throw new RuntimeException('Invalid column inventory in ' . $tableName);
        }
        $hint = $config['columns'][$columnName] ?? null;
        $resolved = resolveAccessor($tableName, $columnName, $column, $hint);
        $nullable = ($column['notNull'] ?? false) !== true && !in_array($columnName, $primaryKey, true);
        $property = camelCase($columnName);
        if (!validGeneratedName($property)) {
            throw new RuntimeException('Column name cannot become a PHP property in ' . $tableName . '.' . $columnName);
        }
        if (isset($properties[$property])) {
            throw new RuntimeException('Column names collide after camelCase conversion in ' . $tableName);
        }
        $properties[$property] = $columnName;

        $type = phpType($resolved, $imports);
        if ($nullable) {
            $type = '?' . $type;
        }
        $constructor[] = '        public ' . $type . ' $' . $property . ',';

        $method = $resolved['accessor'] . ($nullable ? 'OrNull' : '');
        $arguments = var_export($columnName, true);
        if ($resolved['enum'] !== null) {
            $arguments .= ', ' . shortClassName($resolved['enum']) . '::class';
        }
        $assignments[] = '            ' . $property . ': $r->' . $method . '(' . $arguments . '),';

        if ($resolved['accessor'] === 'jsonMap') {
            $paramDocs[] = '     * @param array<string,mixed>' . ($nullable ? '|null' : '') . ' $' . $property;
        } elseif ($resolved['accessor'] === 'jsonList') {
            $paramDocs[] = '     * @param list<mixed>' . ($nullable ? '|null' : '') . ' $' . $property;
        }
    }

    if (in_array($config['class'], $imports, true)) {
        throw new RuntimeException('An imported type conflicts with generated row class ' . $config['class']);
    }

    $constructorDoc = '';
    if ($paramDocs !== []) {
        $constructorDoc = "    /**\n" . implode("\n", $paramDocs) . "\n     */\n";
    }

    $useLines = '';
    $sortedImports = [];
    foreach ($imports as $class => $short) {
        $sortedImports[$class] = $short;
    }
    uksort($sortedImports, static fn(string $left, string $right): int => str_replace('\\', ' ', $left) <=> str_replace('\\', ' ', $right));
    foreach ($sortedImports as $class => $short) {
        $useLines .= 'use ' . $class . ";\n";
    }

    $inlineArguments = implode(', ', array_map(static fn(string $line): string => rtrim(trim($line), ','), $assignments));
    $inlineReturn = '        return new self(' . $inlineArguments . ');';
    $returnExpression = strlen($inlineReturn) <= 140
        ? $inlineReturn . "\n"
        : '        return new self(' . "\n" . implode("\n", $assignments) . "\n" . '        );' . "\n";

    $template = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace %s;

        %s
        // @generated by experiments/dx-026/generate.php; do not edit.
        final readonly class %s
        {
        %s    public function __construct(
        %s
            ) {}

            /** @param array<string,mixed> $row */
            public static function fromRow(array $row): self
            {
                $r = new Row($row);
        %s    }
        }

        PHP;

    return sprintf($template, $namespace, $useLines, $config['class'], $constructorDoc, implode("\n", $constructor), $returnExpression);
}

/**
 * @param array<array-key,mixed> $column
 * @return array{accessor:string,enum:?string}
 */
function resolveAccessor(string $tableName, string $columnName, array $column, mixed $hint): array
{
    $type = strtoupper((string) ($column['type'] ?? ''));
    $natural = match ($type) {
        'INTEGER' => 'int',
        'TEXT' => 'string',
        'REAL' => 'float',
        default => throw new RuntimeException('Unsupported SQLite type in ' . $tableName . '.' . $columnName . ': ' . $type),
    };
    if ($hint === null) {
        return ['accessor' => $natural, 'enum' => null];
    }

    $enum = null;
    if (is_string($hint)) {
        $accessor = $hint;
    } elseif (is_array($hint) && array_keys($hint) === ['enum'] && is_string($hint['enum'])) {
        $accessor = 'enum';
        $enum = $hint['enum'];
        if (!validClassReference($enum)) {
            throw new RuntimeException('Invalid enum class hint for ' . $tableName . '.' . $columnName);
        }
    } else {
        throw new RuntimeException('Invalid PHP column hint for ' . $tableName . '.' . $columnName);
    }

    $known = ['int', 'string', 'bool', 'float', 'decimal', 'jsonMap', 'jsonList', 'dateTime', 'enum'];
    if (!in_array($accessor, $known, true)) {
        throw new RuntimeException('Unknown Row accessor hint for ' . $tableName . '.' . $columnName . ': ' . $accessor);
    }

    $compatible = match ($accessor) {
        'int' => $type === 'INTEGER',
        'string' => $type === 'TEXT',
        'bool' => $type === 'INTEGER',
        'float' => $type === 'REAL',
        'decimal', 'jsonMap', 'jsonList', 'dateTime', 'enum' => $type === 'TEXT',
    };
    if (!$compatible) {
        throw new RuntimeException(
            'PHP hint ' . $accessor . ' is incompatible with SQLite type ' . $type . ' in ' . $tableName . '.' . $columnName,
        );
    }

    return ['accessor' => $accessor, 'enum' => $enum];
}

/** @param array<string,string> $imports */
function phpType(array $resolved, array &$imports): string
{
    return match ($resolved['accessor']) {
        'int' => 'int',
        'string', 'decimal' => 'string',
        'bool' => 'bool',
        'float' => 'float',
        'jsonMap', 'jsonList' => 'array',
        'dateTime' => registerImport($imports, DateTimeImmutable::class),
        'enum' => registerImport($imports, (string) $resolved['enum']),
        default => throw new RuntimeException('Unknown accessor type'),
    };
}

/** @param array<string,string> $imports */
function registerImport(array &$imports, string $class): string
{
    $short = shortClassName($class);
    $existing = $imports[$class] ?? null;
    if ($existing !== null) {
        return $existing;
    }
    foreach ($imports as $importedShort) {
        if ($importedShort === $short) {
            throw new RuntimeException('Conflicting generated import short name: ' . $short);
        }
    }
    $imports[$class] = $short;
    return $short;
}

/** @param array<string,string> $rowClasses */
function generateTables(string $namespace, array $rowClasses): string
{
    $methods = [];
    $usedMethods = [];
    foreach ($rowClasses as $class => $tableName) {
        $method = camelCase($tableName);
        if (!validGeneratedName($method)) {
            throw new RuntimeException('Table name cannot become a PHP method: ' . $tableName);
        }
        if (isset($usedMethods[$method])) {
            throw new RuntimeException('Table names collide after camelCase conversion: ' . $method);
        }
        $usedMethods[$method] = true;
        $methods[] =
            '    /** @return Table<'
            . $class
            . '> */'
            . "\n"
            . '    public function '
            . $method
            . '(): Table'
            . "\n"
            . '    {'
            . "\n"
            . '        return $this->db->table('
            . var_export($tableName, true)
            . ', map: '
            . $class
            . '::fromRow(...));'
            . "\n"
            . '    }';
    }

    $template = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace %s;

        use Kaly\Db\Database;
        use Kaly\Db\Table;

        // @generated by experiments/dx-026/generate.php; do not edit.
        final readonly class Tables
        {
            public function __construct(
                private Database $db,
            ) {}

        %s
        }

        PHP;

    return sprintf($template, $namespace, implode("\n\n", $methods));
}

function camelCase(string $name): string
{
    return lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))));
}

function shortClassName(string $class): string
{
    $position = strrpos($class, '\\');
    return $position === false ? $class : substr($class, $position + 1);
}

function validGeneratedName(string $name): bool
{
    return preg_match('/\A[a-z][A-Za-z0-9]*\z/', $name) === 1;
}

function validClassName(string $class): bool
{
    return preg_match('/\A[A-Z][A-Za-z0-9]*\z/', $class) === 1;
}

function validClassReference(string $class): bool
{
    $position = strrpos($class, '\\');
    if ($position === false) {
        return validClassName($class);
    }
    return validNamespace(substr($class, 0, $position)) && validClassName(substr($class, $position + 1));
}

function validNamespace(string $namespace): bool
{
    return preg_match('/\A[A-Za-z][A-Za-z0-9]*(?:\\\\[A-Za-z][A-Za-z0-9]*)*\z/', $namespace) === 1;
}
