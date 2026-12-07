<?php

declare(strict_types=1);

namespace Kaly\Db;

final class Sql
{
    /**
     * @param list<mixed> $params
     */
    public static function expr(string $sql, array $params = []): SqlFragment
    {
        return new SqlFragment($sql, $params);
    }
}
