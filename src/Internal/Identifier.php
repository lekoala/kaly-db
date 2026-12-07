<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

use InvalidArgumentException;
use LogicException;

/** @internal Restricted identifier grammar for portable CRUD, not arbitrary SQL. */
final readonly class Identifier
{
    private string $quote;

    public function __construct(string $driver)
    {
        $this->quote = match ($driver) {
            'sqlite', 'pgsql' => '"',
            'mysql' => '`',
            default => throw new LogicException('CRUD is not supported for PDO driver: ' . $driver),
        };
    }

    public function column(string $name): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid SQL identifier: ' . $name);
        }
        return $this->quote . $name . $this->quote;
    }

    public function table(string $name): string
    {
        $parts = explode('.', $name);
        if (count($parts) > 2) {
            throw new InvalidArgumentException('Expected table or qualifier.table');
        }
        return implode('.', array_map($this->column(...), $parts));
    }
}
