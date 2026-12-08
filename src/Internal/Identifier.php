<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

use InvalidArgumentException;
use LogicException;

/** @internal Restricted identifier grammar for portable CRUD, not arbitrary SQL. */
final readonly class Identifier
{
    private string $quote;

    public function __construct(
        private string $driver,
    ) {
        $this->quote = match ($driver) {
            'sqlite', 'pgsql' => '"',
            'mysql' => '`',
            default => throw new LogicException('CRUD is not supported for PDO driver: ' . $driver),
        };
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /** Validate the portable table grammar before a driver-specific quoter exists. */
    public static function validateTableName(string $name): void
    {
        $parts = explode('.', $name);
        if (count($parts) > 2) {
            throw new InvalidArgumentException('Expected table or qualifier.table');
        }
        foreach ($parts as $part) {
            self::validatePart($part);
        }
    }

    public function column(string $name): string
    {
        self::validatePart($name);
        return $this->quote . $name . $this->quote;
    }

    public function table(string $name): string
    {
        self::validateTableName($name);
        return implode('.', array_map(fn(string $part): string => $this->quote . $part . $this->quote, explode('.', $name)));
    }

    private static function validatePart(string $name): void
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid SQL identifier: ' . $name);
        }
    }
}
