<?php

declare(strict_types=1);

namespace Kaly\Db;

use InvalidArgumentException;
use PDO;

/** An explicitly encoded PDO parameter. No implicit object serialization. */
final readonly class Parameter
{
    private function __construct(
        public mixed $value,
        public int $type,
    ) {}

    public static function text(string $value): self
    {
        return new self($value, PDO::PARAM_STR);
    }

    public static function json(mixed $value): self
    {
        return self::text(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function integer(int $value): self
    {
        return new self($value, PDO::PARAM_INT);
    }

    public static function boolean(bool $value): self
    {
        return new self($value, PDO::PARAM_BOOL);
    }

    public static function null(): self
    {
        return new self(null, PDO::PARAM_NULL);
    }

    /**
     * @param resource|string $value
     */
    public static function lob(mixed $value): self
    {
        if (!is_string($value) && (!is_resource($value) || get_resource_type($value) !== 'stream')) {
            throw new InvalidArgumentException('A LOB must be a string or an open stream');
        }
        return new self($value, PDO::PARAM_LOB);
    }
}
