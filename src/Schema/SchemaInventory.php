<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;

use function array_diff_key;
use function array_intersect_key;
use function array_values;
use function count;
use function ctype_space;
use function hash;
use function is_array;
use function is_string;
use function json_encode;
use function ksort;
use function sort;
use function str_replace;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * Factual database inventory read from native catalogs. The arrays preserve
 * types, defaults, generated expressions, identities, constraints and index
 * definitions in a deterministic form. This is verification input, not a SQL parser.
 *
 * @internal
 */
final readonly class SchemaInventory
{
    /**
     * @param array<string,array<string,mixed>> $tables
     * @param array<string,string> $views
     * @param array<string,list<string>> $types
     */
    private function __construct(
        public string $driver,
        public array $tables,
        public array $views,
        public array $types,
    ) {}

    public static function introspect(PDO $pdo): self
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        return match ($driver) {
            'sqlite' => self::sqlite($pdo),
            'pgsql' => self::postgres($pdo),
            default => throw new LogicException('Schema inventory currently supports sqlite and pgsql'),
        };
    }

    /** @return list<string> */
    public static function differences(self $expected, self $actual): array
    {
        $differences = [];
        if ($expected->driver !== $actual->driver) {
            $differences[] = 'driver differs: ' . $expected->driver . ' vs ' . $actual->driver;
        }

        foreach (['tables', 'views', 'types'] as $section) {
            $left = $expected->{$section};
            $right = $actual->{$section};
            foreach (array_diff_key($left, $right) as $name => $_) {
                $differences[] = "$section.$name missing from actual inventory";
            }
            foreach (array_diff_key($right, $left) as $name => $_) {
                $differences[] = "$section.$name unexpected in actual inventory";
            }
            foreach (array_intersect_key($left, $right) as $name => $expectedValue) {
                if (json_encode($expectedValue, JSON_THROW_ON_ERROR) !== json_encode($right[$name], JSON_THROW_ON_ERROR)) {
                    $differences[] = "$section.$name differs";
                }
            }
        }

        return $differences;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            'driver' => $this->driver,
            'tables' => $this->tables,
            'views' => $this->views,
            'types' => $this->types,
        ], JSON_THROW_ON_ERROR));
    }

    private static function postgres(PDO $pdo): self
    {
        $tables = self::postgresTables($pdo);
        self::postgresColumns($pdo, $tables);
        self::postgresConstraints($pdo, $tables);
        self::postgresIndexes($pdo, $tables);
        foreach ($tables as &$table) {
            $constraints = $table['constraints'] ?? null;
            $indexes = $table['indexes'] ?? null;
            if (!is_array($constraints) || !is_array($indexes)) {
                throw new LogicException('Invalid PostgreSQL inventory intermediate state');
            }
            sort($constraints);
            sort($indexes);
            $table['constraints'] = $constraints;
            $table['indexes'] = $indexes;
        }
        unset($table);

        return new self('pgsql', $tables, self::postgresViews($pdo), self::postgresTypes($pdo));
    }

    /** @return array<string,array<string,mixed>> */
    private static function postgresTables(PDO $pdo): array
    {
        $tables = [];
        foreach (self::rows($pdo, "SELECT n.nspname, c.relname
             FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relkind IN ('r', 'p')
               AND n.nspname NOT IN ('pg_catalog', 'information_schema')
               AND n.nspname NOT LIKE 'pg_toast%'
             ORDER BY n.nspname, c.relname") as $row) {
            $key = self::string($row['nspname'] ?? null) . '.' . self::string($row['relname'] ?? null);
            $tables[$key] = ['columns' => [], 'constraints' => [], 'indexes' => []];
        }

        return $tables;
    }

    /** @param array<string,array<string,mixed>> $tables */
    private static function postgresColumns(PDO $pdo, array &$tables): void
    {
        foreach (self::rows($pdo, "SELECT n.nspname, c.relname, a.attname,
                    format_type(a.atttypid, a.atttypmod) AS type,
                    a.attnotnull, pg_get_expr(ad.adbin, ad.adrelid) AS default_expression,
                    a.attgenerated, a.attidentity
             FROM pg_attribute a
             JOIN pg_class c ON c.oid = a.attrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             LEFT JOIN pg_attrdef ad ON ad.adrelid = a.attrelid AND ad.adnum = a.attnum
             WHERE c.relkind IN ('r', 'p')
               AND n.nspname NOT IN ('pg_catalog', 'information_schema')
               AND n.nspname NOT LIKE 'pg_toast%'
               AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY n.nspname, c.relname, a.attnum") as $row) {
            $key = self::string($row['nspname'] ?? null) . '.' . self::string($row['relname'] ?? null);
            if (!isset($tables[$key])) {
                continue;
            }
            $default = $row['default_expression'] ?? null;
            $columns = $tables[$key]['columns'] ?? null;
            if (!is_array($columns)) {
                throw new LogicException('Invalid PostgreSQL column inventory intermediate state');
            }
            $columns[self::string($row['attname'] ?? null)] = [
                'type' => self::string($row['type'] ?? null),
                'notNull' => self::truthy($row['attnotnull'] ?? null),
                'default' => is_string($default) ? self::normalizeSql($default) : null,
                'generated' => self::string($row['attgenerated'] ?? null),
                'identity' => self::string($row['attidentity'] ?? null),
            ];
            $tables[$key]['columns'] = $columns;
        }
    }

    /** @param array<string,array<string,mixed>> $tables */
    private static function postgresConstraints(PDO $pdo, array &$tables): void
    {
        foreach (self::rows($pdo, "SELECT n.nspname, c.relname, con.conname, con.contype,
                    pg_get_constraintdef(con.oid, true) AS definition
             FROM pg_constraint con
             JOIN pg_class c ON c.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relkind IN ('r', 'p')
               AND n.nspname NOT IN ('pg_catalog', 'information_schema')
             ORDER BY n.nspname, c.relname, con.contype, con.conname") as $row) {
            $key = self::string($row['nspname'] ?? null) . '.' . self::string($row['relname'] ?? null);
            if (!isset($tables[$key])) {
                continue;
            }
            $constraints = $tables[$key]['constraints'] ?? null;
            if (!is_array($constraints)) {
                throw new LogicException('Invalid PostgreSQL constraint inventory intermediate state');
            }
            $constraints[] = [
                'name' => self::string($row['conname'] ?? null),
                'type' => self::string($row['contype'] ?? null),
                'definition' => self::normalizeSql(self::string($row['definition'] ?? null)),
            ];
            $tables[$key]['constraints'] = $constraints;
        }
    }

    /** @param array<string,array<string,mixed>> $tables */
    private static function postgresIndexes(PDO $pdo, array &$tables): void
    {
        foreach (self::rows($pdo, "SELECT schemaname, tablename, indexname, indexdef
             FROM pg_indexes
             WHERE schemaname NOT IN ('pg_catalog', 'information_schema')
             ORDER BY schemaname, tablename, indexname") as $row) {
            $key = self::string($row['schemaname'] ?? null) . '.' . self::string($row['tablename'] ?? null);
            if (!isset($tables[$key])) {
                continue;
            }
            $indexes = $tables[$key]['indexes'] ?? null;
            if (!is_array($indexes)) {
                throw new LogicException('Invalid PostgreSQL index inventory intermediate state');
            }
            $indexes[] = [
                'name' => self::string($row['indexname'] ?? null),
                'definition' => self::normalizeSql(self::string($row['indexdef'] ?? null)),
            ];
            $tables[$key]['indexes'] = $indexes;
        }
    }

    /** @return array<string,string> */
    private static function postgresViews(PDO $pdo): array
    {
        $views = [];
        foreach (self::rows($pdo, "SELECT schemaname, viewname, definition
             FROM pg_views
             WHERE schemaname NOT IN ('pg_catalog', 'information_schema')
             ORDER BY schemaname, viewname") as $row) {
            $key = self::string($row['schemaname'] ?? null) . '.' . self::string($row['viewname'] ?? null);
            $views[$key] = self::normalizeSql(self::string($row['definition'] ?? null));
        }

        return $views;
    }

    /** @return array<string,list<string>> */
    private static function postgresTypes(PDO $pdo): array
    {
        $types = [];
        foreach (self::rows($pdo, "SELECT n.nspname, t.typname, e.enumlabel
             FROM pg_type t
             JOIN pg_namespace n ON n.oid = t.typnamespace
             JOIN pg_enum e ON e.enumtypid = t.oid
             WHERE n.nspname NOT IN ('pg_catalog', 'information_schema')
             ORDER BY n.nspname, t.typname, e.enumsortorder") as $row) {
            $key = self::string($row['nspname'] ?? null) . '.' . self::string($row['typname'] ?? null);
            $types[$key] ??= [];
            $types[$key][] = self::string($row['enumlabel'] ?? null);
        }

        return $types;
    }

    private static function sqlite(PDO $pdo): self
    {
        $tables = [];
        foreach (self::rows($pdo, "SELECT name, sql FROM sqlite_master
             WHERE type = 'table' AND substr(name, 1, 7) <> 'sqlite_'
             ORDER BY name") as $tableRow) {
            $name = self::string($tableRow['name'] ?? null);
            $tables[$name] = [
                'definition' => self::normalizeSql(self::string($tableRow['sql'] ?? null)),
                'columns' => self::sqliteColumns($pdo, $name),
                'primaryKey' => self::sqlitePrimaryKey($pdo, $name),
                'foreignKeys' => self::sqliteForeignKeys($pdo, $name),
                'indexes' => self::sqliteIndexes($pdo, $name),
            ];
        }

        return new self('sqlite', $tables, self::sqliteViews($pdo), []);
    }

    /** @return array<string,array<string,mixed>> */
    private static function sqliteColumns(PDO $pdo, string $table): array
    {
        $columns = [];
        foreach (self::rows($pdo, 'PRAGMA table_xinfo(' . self::sqliteIdent($table) . ')') as $column) {
            $default = $column['dflt_value'] ?? null;
            $columns[self::string($column['name'] ?? null)] = [
                'type' => self::string($column['type'] ?? null),
                'notNull' => (int) ($column['notnull'] ?? 0) === 1,
                'default' => $default === null ? null : (string) $default,
                'hidden' => (int) ($column['hidden'] ?? 0),
            ];
        }

        return $columns;
    }

    /** @return list<string> */
    private static function sqlitePrimaryKey(PDO $pdo, string $table): array
    {
        $primaryKey = [];
        foreach (self::rows($pdo, 'PRAGMA table_xinfo(' . self::sqliteIdent($table) . ')') as $column) {
            $position = (int) ($column['pk'] ?? 0);
            if ($position > 0) {
                $primaryKey[$position] = self::string($column['name'] ?? null);
            }
        }
        ksort($primaryKey);

        return array_values($primaryKey);
    }

    /** @return list<array<string,mixed>> */
    private static function sqliteForeignKeys(PDO $pdo, string $table): array
    {
        $foreignKeys = [];
        foreach (self::rows($pdo, 'PRAGMA foreign_key_list(' . self::sqliteIdent($table) . ')') as $fk) {
            $id = (int) ($fk['id'] ?? 0);
            $referencedTable = self::string($fk['table'] ?? null);
            $referencedColumn = $fk['to'] ?? null;
            if ($referencedColumn === null) {
                $referencedColumn = self::sqliteImplicitReferencedColumn($pdo, $referencedTable);
            }
            $foreignKeys[$id]['columns'][] = self::string($fk['from'] ?? null);
            $foreignKeys[$id]['references'] = $referencedTable;
            $foreignKeys[$id]['referencedColumns'][] = self::string($referencedColumn);
            $foreignKeys[$id]['onUpdate'] = self::string($fk['on_update'] ?? null);
            $foreignKeys[$id]['onDelete'] = self::string($fk['on_delete'] ?? null);
            $foreignKeys[$id]['match'] = self::string($fk['match'] ?? null);
        }

        return array_values($foreignKeys);
    }

    private static function sqliteImplicitReferencedColumn(PDO $pdo, string $table): string
    {
        $primaryKey = self::sqlitePrimaryKey($pdo, $table);
        if (count($primaryKey) !== 1) {
            throw new RuntimeException('SQLite implicit foreign key references require a single-column primary key: ' . $table);
        }

        return $primaryKey[0];
    }

    /** @return list<array<string,mixed>> */
    private static function sqliteIndexes(PDO $pdo, string $table): array
    {
        $indexes = [];
        foreach (self::rows($pdo, 'PRAGMA index_list(' . self::sqliteIdent($table) . ')') as $index) {
            $indexName = self::string($index['name'] ?? null);
            $quoted = $pdo->quote($indexName);
            if (!is_string($quoted)) {
                throw new RuntimeException('Cannot quote SQLite index name');
            }
            $indexRows = self::rows($pdo, "SELECT sql FROM sqlite_master WHERE type = 'index' AND name = $quoted");
            $indexSql = $indexRows[0]['sql'] ?? '';
            $indexes[] = [
                'name' => $indexName,
                'unique' => (int) ($index['unique'] ?? 0) === 1,
                'origin' => self::string($index['origin'] ?? null),
                'partial' => (int) ($index['partial'] ?? 0) === 1,
                'definition' => is_string($indexSql) ? self::normalizeSql($indexSql) : '',
            ];
        }
        sort($indexes);

        return $indexes;
    }

    /** @return array<string,string> */
    private static function sqliteViews(PDO $pdo): array
    {
        $views = [];
        foreach (self::rows($pdo, "SELECT name, sql FROM sqlite_master WHERE type = 'view' ORDER BY name") as $row) {
            $views[self::string($row['name'] ?? null)] = self::normalizeSql(self::string($row['sql'] ?? null));
        }

        return $views;
    }

    /** @return list<array<array-key,mixed>> */
    private static function rows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if (!$statement instanceof PDOStatement) {
            throw new RuntimeException('Schema inventory query failed');
        }

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('Schema inventory query returned a non-array row');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private static function sqliteIdent(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Collapse whitespace outside string and identifier quotes only. SQL bytes
     * inside quotes are significant and must remain part of comparisons.
     */
    private static function normalizeSql(string $sql): string
    {
        $normalized = '';
        $quote = null;
        $whitespace = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                $normalized .= $char;
                if ($char === $quote) {
                    if (($i + 1) < $length && $sql[$i + 1] === $quote) {
                        $normalized .= $sql[++$i];
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                if ($whitespace && $normalized !== '') {
                    $normalized .= ' ';
                }
                $whitespace = false;
                $quote = $char;
                $normalized .= $char;
                continue;
            }
            if (ctype_space($char)) {
                $whitespace = true;
                continue;
            }

            if ($whitespace && $normalized !== '') {
                $normalized .= ' ';
            }
            $whitespace = false;
            $normalized .= $char;
        }

        return $normalized;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('Schema catalog query returned an unexpected non-string value');
        }

        return $value;
    }
}
