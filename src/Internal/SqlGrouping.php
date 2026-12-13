<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

/** @internal Shared textual grouping for developer-authored SQL fragments. */
final class SqlGrouping
{
    private function __construct() {}

    public static function parenthesize(string $sql): string
    {
        return '(' . $sql . "\n)";
    }
}
