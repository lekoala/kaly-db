<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use Kaly\Db\Parameter;
use Kaly\Db\ParameterEncoder;
use PDO;
use PDOStatement;
use RuntimeException;

/** @internal */
final readonly class ParameterBinder
{
    /** @var list<ParameterEncoder> */
    private array $encoders;

    /**
     * @param list<ParameterEncoder> $encoders
     */
    public function __construct(array $encoders = [])
    {
        // Runtime guards: PHP does not enforce the docblock type.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if (!array_is_list($encoders)) {
            throw new InvalidArgumentException('Parameter encoders must be a list');
        }
        foreach ($encoders as $encoder) {
            // @mago-expect analysis:impossible-condition
            if (!$encoder instanceof ParameterEncoder) {
                throw new InvalidArgumentException('Parameter encoders must implement ParameterEncoder');
            }
        }
        $this->encoders = $encoders;
    }

    /**
     * @param array<array-key, mixed> $params
     */
    public function bind(PDOStatement $statement, array $params): void
    {
        $positional = array_is_list($params);
        foreach ($params as $key => $value) {
            if (!$positional && (!is_string($key) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1)) {
                throw new InvalidArgumentException('Use a positional list or a named map (without leading colon)');
            }
            $parameter = $this->encode($value);
            if (!$statement->bindValue(is_int($key) ? $key + 1 : ':' . $key, $parameter->value, $parameter->type)) {
                throw new RuntimeException('Could not bind parameter');
            }
        }
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, Parameter>
     */
    public function encodeAll(array $params): array
    {
        $positional = array_is_list($params);
        $encoded = [];
        foreach ($params as $key => $value) {
            if (!$positional && (!is_string($key) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1)) {
                throw new InvalidArgumentException('Use a positional list or a named map (without leading colon)');
            }
            $encoded[$key] = $this->encode($value);
        }
        return $encoded;
    }

    /**
     * @param array<array-key, Parameter> $parameters
     */
    public function bindEncoded(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $key => $parameter) {
            if (!$statement->bindValue(is_int($key) ? $key + 1 : ':' . $key, $parameter->value, $parameter->type)) {
                throw new RuntimeException('Could not bind parameter');
            }
        }
    }

    public function encode(mixed $value): Parameter
    {
        if ($value instanceof Parameter) {
            self::assertValidLob($value);
            return $value;
        }
        if (is_object($value)) {
            foreach ($this->encoders as $encoder) {
                $parameter = $encoder->encode($value);
                if ($parameter !== null) {
                    self::assertValidLob($parameter);
                    return $parameter;
                }
            }
        }
        if ($value instanceof BackedEnum) {
            return $this->encode($value->value);
        }
        return match (true) {
            $value === null => Parameter::null(),
            is_bool($value) => Parameter::boolean($value),
            is_int($value) => Parameter::integer($value),
            is_string($value) => Parameter::text($value),
            is_float($value) && is_finite($value) => Parameter::text(json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            )),
            default => throw new InvalidArgumentException(
                'Unsupported parameter type: ' . get_debug_type($value) . match (true) {
                    $value instanceof DateTimeInterface => ' (pass encoders: [new DateTimeEncoder()] or bind formatted text)',
                    is_object($value) => ' (pass a ParameterEncoder in encoders, or bind a Parameter)',
                    default => '',
                },
            ),
        };
    }

    private static function assertValidLob(Parameter $parameter): void
    {
        if ($parameter->type !== PDO::PARAM_LOB || is_string($parameter->value)) {
            return;
        }
        if (!is_resource($parameter->value) || get_resource_type($parameter->value) !== 'stream') {
            throw new InvalidArgumentException('A LOB stream must still be open when bound');
        }
    }
}
