<?php

declare(strict_types=1);

namespace Kaly\Db\Postgres;

use InvalidArgumentException;
use RuntimeException;

/**
 * Inspection helper for one decoded PostgreSQL JSON execution plan.
 *
 * PostgreSQL owns the plan model. This type deliberately keeps the original
 * decoded JSON available and only provides small structural helpers instead of
 * mirroring every possible plan node.
 */
final readonly class QueryPlan
{
    /**
     * @param array<array-key,mixed> $raw Decoded PostgreSQL `EXPLAIN (FORMAT JSON)` output.
     */
    public function __construct(
        private array $raw,
    ) {
        $this->root();
    }

    /** @return array<array-key,mixed> */
    public function raw(): array
    {
        return $this->raw;
    }

    /** @return list<array<string,mixed>> Pre-order flattened plan tree. */
    public function nodes(): array
    {
        $nodes = [];
        self::flatten($this->root(), $nodes);

        return $nodes;
    }

    /** Index usage includes scan nodes and PostgreSQL conflict arbiter indexes. */
    public function usesIndex(string $name): bool
    {
        if ($name === '') {
            throw new InvalidArgumentException('Index name cannot be empty');
        }

        foreach ($this->nodes() as $node) {
            if (($node['Index Name'] ?? null) === $name) {
                return true;
            }
            $arbiterIndexes = $node['Conflict Arbiter Indexes'] ?? [];
            if (is_array($arbiterIndexes) && in_array($name, $arbiterIndexes, true)) {
                return true;
            }
        }
        return false;
    }

    public function hasSequentialScan(string $table): bool
    {
        if ($table === '') {
            throw new InvalidArgumentException('Table name cannot be empty');
        }

        foreach ($this->nodes() as $node) {
            if (($node['Node Type'] ?? null) === 'Seq Scan' && ($node['Relation Name'] ?? null) === $table) {
                return true;
            }
        }
        return false;
    }

    public function estimatedRows(): float
    {
        return $this->rootNumber('Plan Rows');
    }

    public function totalCost(): float
    {
        return $this->rootNumber('Total Cost');
    }

    /**
     * @param array<string,mixed> $node
     * @param list<array<string,mixed>> $nodes
     */
    private static function flatten(array $node, array &$nodes): void
    {
        $nodes[] = $node;
        $children = $node['Plans'] ?? [];
        if (!is_array($children)) {
            return;
        }
        foreach ($children as $child) {
            if (is_array($child)) {
                /** @var array<string,mixed> $child */
                self::flatten($child, $nodes);
            }
        }
    }

    /** @return array<string,mixed> */
    private function root(): array
    {
        if (!array_is_list($this->raw) || count($this->raw) !== 1) {
            throw new InvalidArgumentException('A PostgreSQL query plan must contain exactly one top-level entry');
        }
        $entry = $this->raw[0] ?? null;
        if (!is_array($entry) || !isset($entry['Plan']) || !is_array($entry['Plan'])) {
            throw new InvalidArgumentException('A PostgreSQL query plan must contain a Plan object');
        }

        /** @var array<string,mixed> */
        return $entry['Plan'];
    }

    private function rootNumber(string $key): float
    {
        $value = $this->root()[$key] ?? null;
        if (!is_int($value) && !is_float($value)) {
            throw new RuntimeException('PostgreSQL query plan root is missing numeric ' . $key);
        }
        return (float) $value;
    }
}
