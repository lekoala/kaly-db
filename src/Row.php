<?php

declare(strict_types=1);

namespace Kaly\Db;

use BackedEnum;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

/**
 * Strict decoder for one associative PDO row.
 * Missing columns, NULL values and invalid representations are distinct contract failures.
 */
final readonly class Row
{
    private const string DATETIME_PATTERN = '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}(?::?\d{2})?)\z/';
    private const string FLOAT_PATTERN = '/\A[+-]?((?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+))(?:[eE][+-]?[0-9]+)?\z/';

    /** @param array<string,mixed> $values */
    public function __construct(
        private array $values,
    ) {}

    /** Raw column value, including NULL. Only a missing column fails. */
    public function value(string $column): mixed
    {
        if ($column === '') {
            throw new InvalidArgumentException('Column name cannot be empty');
        }
        if (!array_key_exists($column, $this->values)) {
            throw new UnexpectedValueException('Missing column "' . $column . '"');
        }
        return $this->values[$column];
    }

    /** Native integer or canonical integer string. */
    public function int(string $column): int
    {
        return self::intValue($this->nonNull($column), $column);
    }

    /** Native integer, canonical integer string or NULL. */
    public function intOrNull(string $column): ?int
    {
        $value = $this->value($column);
        return $value === null ? null : self::intValue($value, $column);
    }

    /** String only, without implicit scalar conversion. */
    public function string(string $column): string
    {
        return self::stringValue($this->nonNull($column), $column);
    }

    /** String or NULL, without implicit scalar conversion. */
    public function stringOrNull(string $column): ?string
    {
        $value = $this->value($column);
        return $value === null ? null : self::stringValue($value, $column);
    }

    /** Boolean, 0, 1, '0', '1', 't' or 'f'. */
    public function bool(string $column): bool
    {
        return self::boolValue($this->nonNull($column), $column);
    }

    /** Boolean, 0, 1, '0', '1', 't', 'f' or NULL. */
    public function boolOrNull(string $column): ?bool
    {
        $value = $this->value($column);
        return $value === null ? null : self::boolValue($value, $column);
    }

    /**
     * Finite numeric value or numeric string.
     * Nonzero text that underflows to zero is rejected.
     */
    public function float(string $column): float
    {
        return self::floatValue($this->nonNull($column), $column);
    }

    /**
     * Finite numeric value, numeric string or NULL.
     * Nonzero text that underflows to zero is rejected.
     */
    public function floatOrNull(string $column): ?float
    {
        $value = $this->value($column);
        return $value === null ? null : self::floatValue($value, $column);
    }

    /**
     * Exact decimal text, without float conversion.
     * The textual representation is preserved; approximate floats are rejected.
     */
    public function decimal(string $column): string
    {
        return self::decimalValue($this->nonNull($column), $column);
    }

    /**
     * Exact decimal text or NULL, without float conversion.
     * The textual representation is preserved; approximate floats are rejected.
     */
    public function decimalOrNull(string $column): ?string
    {
        $value = $this->value($column);
        return $value === null ? null : self::decimalValue($value, $column);
    }

    /**
     * Decode a JSON object ({...}) as an associative array.
     *
     * @return array<string,mixed>
     */
    public function jsonMap(string $column): array
    {
        return self::jsonMapValue($this->string($column), $column);
    }

    /**
     * Decode a JSON object ({...}) as an associative array, or return NULL.
     *
     * @return array<string,mixed>|null
     */
    public function jsonMapOrNull(string $column): ?array
    {
        $json = $this->stringOrNull($column);
        return $json === null ? null : self::jsonMapValue($json, $column);
    }

    /**
     * Decode a JSON array ([...]) as a list.
     *
     * @return list<mixed>
     */
    public function jsonList(string $column): array
    {
        return self::jsonListValue($this->string($column), $column);
    }

    /**
     * Decode a JSON array ([...]) as a list, or return NULL.
     *
     * @return list<mixed>|null
     */
    public function jsonListOrNull(string $column): ?array
    {
        $json = $this->stringOrNull($column);
        return $json === null ? null : self::jsonListValue($json, $column);
    }

    /**
     * SQL timestamp with explicit timezone offset.
     * Accepts a numeric offset or Z. Naive database timestamps are rejected instead of receiving an invented timezone.
     * Up to six fractional digits are preserved; longer input is invalid rather than truncated.
     * Numeric offsets outside ±15:59 are rejected.
     */
    public function dateTime(string $column): DateTimeImmutable
    {
        return self::dateTimeValue($this->nonNull($column), $column);
    }

    /**
     * SQL timestamp with explicit timezone offset, or NULL.
     * Conversion errors are never hidden as NULL.
     */
    public function dateTimeOrNull(string $column): ?DateTimeImmutable
    {
        $value = $this->value($column);
        return $value === null ? null : self::dateTimeValue($value, $column);
    }

    /**
     * Decode a column into the specified backed enum.
     *
     * @template T of BackedEnum
     * @param class-string<T> $enum
     * @return T
     */
    public function enum(string $column, string $enum): BackedEnum
    {
        return self::enumValue($this->nonNull($column), $column, $enum);
    }

    /**
     * Decode a column into the specified backed enum, or return NULL.
     *
     * @template T of BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    public function enumOrNull(string $column, string $enum): ?BackedEnum
    {
        $value = $this->value($column);
        return $value === null ? null : self::enumValue($value, $column, $enum);
    }

    private function nonNull(string $column): mixed
    {
        $value = $this->value($column);
        if ($value === null) {
            throw new UnexpectedValueException('Unexpected NULL in column "' . $column . '"');
        }
        return $value;
    }

    private static function intValue(mixed $value, string $column): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $int = (int) $value;
            if ((string) $int === $value) {
                return $int;
            }
        }
        throw self::invalid('integer', $column, $value);
    }

    private static function stringValue(mixed $value, string $column): string
    {
        if (!is_string($value)) {
            throw self::invalid('string', $column, $value);
        }
        return $value;
    }

    private static function boolValue(mixed $value, string $column): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === '0' || $value === 'f') {
            return false;
        }
        if ($value === 1 || $value === '1' || $value === 't') {
            return true;
        }
        throw self::invalid('boolean', $column, $value);
    }

    private static function floatValue(mixed $value, string $column): float
    {
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_float($value) && is_finite($value)) {
            return $value;
        }
        $parts = [];
        if (is_string($value) && preg_match(self::FLOAT_PATTERN, $value, $parts) === 1 && is_numeric($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                if ($float === 0.0 && preg_match('/[1-9]/', $parts[1]) === 1) {
                    throw new UnexpectedValueException('Float underflow in column "' . $column . '"');
                }
                return $float;
            }
        }
        throw self::invalid('finite float', $column, $value);
    }

    private static function decimalValue(mixed $value, string $column): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value) || preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/', $value) !== 1) {
            throw self::invalid('exact decimal string', $column, $value);
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private static function jsonMapValue(string $json, string $column): array
    {
        $decoded = self::decodeJson($json, $column);
        $trimmed = ltrim($json);
        if (!str_starts_with($trimmed, '{') || !is_array($decoded)) {
            throw self::unexpectedJsonShape('object', $decoded, $trimmed, $column);
        }
        foreach (array_keys($decoded) as $key) {
            if (!is_string($key)) {
                throw new UnexpectedValueException('Expected string keys in JSON object column "' . $column . '"');
            }
        }
        /** @var array<string,mixed> $decoded */
        return $decoded;
    }

    /** @return list<mixed> */
    private static function jsonListValue(string $json, string $column): array
    {
        $decoded = self::decodeJson($json, $column);
        $trimmed = ltrim($json);
        if (!str_starts_with($trimmed, '[') || !is_array($decoded) || !array_is_list($decoded)) {
            throw self::unexpectedJsonShape('list', $decoded, $trimmed, $column);
        }
        return $decoded;
    }

    private static function unexpectedJsonShape(string $expected, mixed $decoded, string $trimmed, string $column): UnexpectedValueException
    {
        $actual = self::jsonKind($decoded, $trimmed);
        $message = 'Expected a JSON ' . $expected . ' in column "' . $column . '", got ' . $actual . '.';
        if ($expected === 'object' && str_starts_with($trimmed, '[')) {
            $message .= ' Use jsonList() instead.';
        } elseif ($expected === 'list' && str_starts_with($trimmed, '{')) {
            $message .= ' Use jsonMap() instead.';
        }
        return new UnexpectedValueException($message);
    }

    private static function jsonKind(mixed $decoded, string $trimmed): string
    {
        if (str_starts_with($trimmed, '{')) {
            return 'a JSON object';
        }
        if (str_starts_with($trimmed, '[')) {
            return 'a JSON list';
        }
        if (is_string($decoded)) {
            return str_starts_with($trimmed, '"') ? 'a JSON string' : 'a JSON number';
        }
        if (is_int($decoded) || is_float($decoded)) {
            return 'a JSON number';
        }
        if (is_bool($decoded)) {
            return 'a JSON boolean';
        }
        if ($decoded === null) {
            return 'JSON null';
        }
        return 'a JSON value';
    }

    private static function decodeJson(string $json, string $column): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $error) {
            throw new UnexpectedValueException('Invalid JSON in column "' . $column . '"', 0, $error);
        }
    }

    private static function dateTimeValue(mixed $value, string $column): DateTimeImmutable
    {
        $parts = [];
        if (!is_string($value) || preg_match(self::DATETIME_PATTERN, $value, $parts) !== 1) {
            throw self::invalidDateTime($column, $value);
        }

        $offset = self::normalizeOffset($parts[8]);
        if ($offset === null) {
            throw self::invalidDateTime($column, $value);
        }
        $fraction = str_pad($parts[7] ?? '0', 6, '0', STR_PAD_RIGHT);
        $normalized = sprintf(
            '%s-%s-%s %s:%s:%s.%s%s',
            $parts[1],
            $parts[2],
            $parts[3],
            $parts[4],
            $parts[5],
            $parts[6],
            $fraction,
            $offset,
        );
        $dateTime = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.uP', $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            !$dateTime instanceof DateTimeImmutable
            || $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
            || $dateTime->format('Y-m-d H:i:s.uP') !== $normalized
        ) {
            throw self::invalidDateTime($column, $value);
        }
        return $dateTime;
    }

    private static function normalizeOffset(string $offset): ?string
    {
        if ($offset === 'Z') {
            return '+00:00';
        }
        $sign = $offset[0];
        $body = substr($offset, 1);
        if (str_contains($body, ':')) {
            [$hours, $minutes] = explode(':', $body, 2);
        } elseif (strlen($body) === 2) {
            $hours = $body;
            $minutes = '00';
        } else {
            $hours = substr($body, 0, 2);
            $minutes = substr($body, 2, 2);
        }
        if ((int) $hours > 15 || (int) $minutes > 59) {
            return null;
        }
        return $sign . $hours . ':' . $minutes;
    }

    /**
     * @template T of BackedEnum
     * @param class-string<T> $enum
     * @return T
     */
    private static function enumValue(mixed $value, string $column, string $enum): BackedEnum
    {
        if (!enum_exists($enum)) {
            throw new InvalidArgumentException('Enum class must be a backed enum: ' . $enum);
        }
        // enum_exists() proves a concrete enum at runtime; class-string alone can denote an interface to the analyzer.
        // @mago-expect analysis:possibly-static-access-on-interface
        $cases = $enum::cases();
        if ($cases === []) {
            throw new InvalidArgumentException('Enum class must declare at least one case: ' . $enum);
        }
        $first = $cases[0];
        if (!isset($first->value)) {
            throw new InvalidArgumentException('Enum class must be a backed enum: ' . $enum);
        }
        $backing = is_int($first->value) ? self::intValue($value, $column) : self::stringValue($value, $column);
        // The enum class is concrete after enum_exists(); Mago cannot narrow class-string away from interfaces.
        // @mago-expect analysis:possibly-static-access-on-interface
        $case = $enum::tryFrom($backing);
        if ($case instanceof BackedEnum) {
            return $case;
        }
        throw new UnexpectedValueException('Unexpected backing value in column "' . $column . '" for enum "' . $enum . '"');
    }

    private static function invalid(string $expected, string $column, mixed $value): UnexpectedValueException
    {
        return new UnexpectedValueException('Expected ' . $expected . ' in column "' . $column . '", got ' . get_debug_type($value));
    }

    private static function invalidDateTime(string $column, mixed $value): UnexpectedValueException
    {
        return self::invalid('SQL date-time with explicit timezone', $column, $value);
    }
}
