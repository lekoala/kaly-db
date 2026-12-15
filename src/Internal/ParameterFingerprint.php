<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

use HashContext;
use Kaly\Db\Parameter;

/**
 * Process-local parameter identity. The HMAC key never leaves the process and
 * the output cannot be used to recover or dictionary-search bound values.
 *
 * @internal
 */
final class ParameterFingerprint
{
    private static ?string $key = null;

    /**
     * @param array<array-key, Parameter> $parameters Encoded parameters, before PDO positional re-indexing.
     */
    public static function hash(array $parameters): string
    {
        if (!array_is_list($parameters)) {
            ksort($parameters, SORT_STRING);
        }

        $context = hash_init('sha256', HASH_HMAC, self::key());
        self::write($context, 'kaly-db-parameter-fingerprint-v1');
        self::write($context, (string) count($parameters));

        foreach ($parameters as $key => $parameter) {
            self::write($context, is_int($key) ? 'positional' : 'named');
            self::write($context, (string) $key);
            self::write($context, (string) $parameter->type);
            self::write($context, self::valueIdentity($parameter));
        }

        return hash_final($context);
    }

    private static function key(): string
    {
        return self::$key ??= random_bytes(32);
    }

    private static function write(HashContext $context, string $value): void
    {
        hash_update($context, pack('N', strlen($value)));
        hash_update($context, $value);
    }

    private static function valueIdentity(Parameter $parameter): string
    {
        $value = $parameter->value;

        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean:' . ($value ? '1' : '0'),
            is_int($value) => 'integer:' . $value,
            is_string($value) => 'string:' . $value,
            is_resource($value) => 'resource:' . get_resource_type($value) . ':' . get_resource_id($value),
            default => 'unknown:' . get_debug_type($value),
        };
    }
}
