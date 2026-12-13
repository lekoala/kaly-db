<?php

declare(strict_types=1);

namespace Kaly\Db;

use InvalidArgumentException;

final class Sql
{
    /**
     * @param list<mixed> $params
     */
    public static function expr(string $sql, array $params = []): SqlFragment
    {
        return new SqlFragment($sql, $params);
    }

    /**
     * Compose predicates with explicit grouping and positional parameter order.
     * The fragments remain developer-authored SQL; no operator language is introduced.
     */
    public static function and(SqlFragment ...$parts): SqlFragment
    {
        return self::compose('AND', $parts);
    }

    /**
     * Compose predicates with explicit grouping and positional parameter order.
     * The fragments remain developer-authored SQL; no operator language is introduced.
     */
    public static function or(SqlFragment ...$parts): SqlFragment
    {
        return self::compose('OR', $parts);
    }

    /**
     * @param array<array-key,SqlFragment> $parts
     */
    private static function compose(string $operator, array $parts): SqlFragment
    {
        if ($parts === []) {
            throw new InvalidArgumentException('Sql::' . strtolower($operator) . '() requires at least one SQL fragment');
        }

        $sql = [];
        $params = [];
        foreach ($parts as $part) {
            $sql[] = self::group($part->sql);
            array_push($params, ...$part->params);
        }

        return new SqlFragment(implode(' ' . $operator . ' ', $sql), $params);
    }

    private static function group(string $sql): string
    {
        $lineComment = preg_match('/(?:--|#)[^\r\n]*\z/', $sql) === 1;
        return '(' . $sql . ($lineComment ? "\n" : '') . ')';
    }
}
