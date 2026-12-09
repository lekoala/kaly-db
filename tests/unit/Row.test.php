<?php

declare(strict_types=1);

use Kaly\Db\DateTimeEncoder;
use Kaly\Db\Row;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

enum RowStringStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

enum RowIntegerStatus: int
{
    case Disabled = 0;
    case Enabled = 1;
}

return [
    test('scalar values use strict PDO-adapted representations', static function (): void {
        $row = new Row([
            'int' => 42,
            'int_text' => '42',
            'string' => 'hello',
            'bool' => true,
            'bool_zero' => 0,
            'bool_one' => '1',
            'bool_pg_true' => 't',
            'bool_pg_false' => 'f',
            'float' => 1.25,
            'float_int' => 2,
            'float_text' => '2.5e1',
            'decimal' => '9.50',
            'null' => null,
        ]);

        expect($row->int('int'))->toBe(42);
        expect($row->int('int_text'))->toBe(42);
        expect($row->string('string'))->toBe('hello');
        expect($row->bool('bool'))->toBe(true);
        expect($row->bool('bool_zero'))->toBe(false);
        expect($row->bool('bool_one'))->toBe(true);
        expect($row->bool('bool_pg_true'))->toBe(true);
        expect($row->bool('bool_pg_false'))->toBe(false);
        expect($row->float('float'))->toBe(1.25);
        expect($row->float('float_int'))->toBe(2.0);
        expect($row->float('float_text'))->toBe(25.0);
        expect($row->decimal('decimal'))->toBe('9.50');
        expect($row->value('null'))->toBe(null);
    }),

    test('integer strings use canonical round-trips including PHP integer bounds', static function (): void {
        $row = new Row([
            'min' => (string) PHP_INT_MIN,
            'max' => (string) PHP_INT_MAX,
            'below_min' => '-9223372036854775809',
            'above_max' => '9223372036854775808',
            'plus' => '+42',
        ]);

        expect($row->int('min'))->toBe(PHP_INT_MIN);
        expect($row->int('max'))->toBe(PHP_INT_MAX);
        expect(static fn() => $row->int('below_min'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->int('above_max'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->int('plus'))->toThrow(UnexpectedValueException::class);
    }),

    test('missing, null and invalid values remain distinct and column-aware', static function (): void {
        $row = new Row([
            'null' => null,
            'invalid_int' => 'abc',
            'fractional_int' => '42.5',
            'noncanonical_int' => '042',
            'bool_text' => 'yes',
        ]);

        expect(static fn() => $row->int('missing'))->toThrow(UnexpectedValueException::class, 'Missing column "missing"');
        expect(static fn() => $row->int('null'))->toThrow(UnexpectedValueException::class, 'Unexpected NULL in column "null"');
        expect(static fn() => $row->int('invalid_int'))
            ->toThrow(UnexpectedValueException::class, 'Expected integer in column "invalid_int", got string');
        expect(static fn() => $row->int('fractional_int'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->int('noncanonical_int'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->bool('bool_text'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->intOrNull('missing'))->toThrow(UnexpectedValueException::class, 'Missing column "missing"');
        expect($row->intOrNull('null'))->toBe(null);
        expect(static fn() => $row->intOrNull('invalid_int'))->toThrow(UnexpectedValueException::class);
    }),

    test('invalid scalar representations never coerce silently', static function (): void {
        $row = new Row([
            'int_as_string' => 42,
            'decimal_float' => 9.5,
            'decimal_scientific' => '1e2',
            'decimal_trailing_dot' => '1.',
            'float_infinite' => '1e999',
            'float_underflow' => '1e-999',
            'negative_float_underflow' => '-1e-999',
            'zero_float_exponent' => '0e-999',
            'float_text' => 'abc',
        ]);

        expect(static fn() => $row->string('int_as_string'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->decimal('decimal_float'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->decimal('decimal_scientific'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->decimal('decimal_trailing_dot'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->float('float_infinite'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->float('float_underflow'))
            ->toThrow(UnexpectedValueException::class, 'Float underflow in column "float_underflow"');
        expect(static fn() => $row->float('negative_float_underflow'))->toThrow(UnexpectedValueException::class, 'Float underflow');
        expect($row->float('zero_float_exponent'))->toBe(0.0);
        expect(static fn() => $row->floatOrNull('float_text'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->decimalOrNull('decimal_float'))->toThrow(UnexpectedValueException::class);
    }),

    test('JSON objects and lists validate shape and malformed input', static function (): void {
        $row = new Row([
            'map' => ' {"featured":true,"labels":["a"]} ',
            'empty_map' => '{}',
            'list' => '[1,"two",null]',
            'empty_list' => '[]',
            'invalid_json' => '{broken',
            'invalid_wrong_shape' => '[broken',
            'json_number' => '123',
            'oversized_positive' => '9223372036854775808',
            'oversized_negative' => '-9223372036854775809',
            'quoted_digits' => '"9223372036854775808"',
            'numeric_key' => '{"1":"numeric"}',
            'big_integer' => '{"value":9223372036854775808}',
            'small_integer' => '{"value":42}',
        ]);

        expect($row->jsonMap('map'))->toBe(['featured' => true, 'labels' => ['a']]);
        expect($row->jsonMap('empty_map'))->toBe([]);
        expect($row->jsonList('list'))->toBe([1, 'two', null]);
        expect($row->jsonList('empty_list'))->toBe([]);
        expect(static fn() => $row->jsonMap('list'))->toThrow(UnexpectedValueException::class, 'got a JSON list. Use jsonList() instead.');
        expect(static fn() => $row->jsonList('map'))->toThrow(UnexpectedValueException::class, 'got a JSON object. Use jsonMap() instead.');
        expect(static fn() => $row->jsonMap('invalid_json'))
            ->toThrow(UnexpectedValueException::class, 'Invalid JSON in column "invalid_json"');
        expect(static fn() => $row->jsonMap('invalid_wrong_shape'))
            ->toThrow(UnexpectedValueException::class, 'Invalid JSON in column "invalid_wrong_shape"');

        try {
            $row->jsonMap('json_number');
            throw new LogicException('Expected a JSON shape failure');
        } catch (UnexpectedValueException $error) {
            expect($error->getMessage())->toBe('Expected a JSON object in column "json_number", got a JSON number.');
        }
        expect(static fn() => $row->jsonMap('oversized_positive'))->toThrow(UnexpectedValueException::class, 'got a JSON number.');
        expect(static fn() => $row->jsonMapOrNull('oversized_negative'))->toThrow(UnexpectedValueException::class, 'got a JSON number.');
        expect(static fn() => $row->jsonListOrNull('quoted_digits'))->toThrow(UnexpectedValueException::class, 'got a JSON string.');
        expect(static fn() => $row->jsonMap('numeric_key'))
            ->toThrow(UnexpectedValueException::class, 'Expected string keys in JSON object column "numeric_key"');
        expect($row->jsonMap('big_integer'))->toBe(['value' => '9223372036854775808']);
        expect($row->jsonMap('small_integer'))->toBe(['value' => 42]);
    }),

    test('dateTime requires an explicit offset and preserves microseconds', static function (): void {
        $row = new Row([
            'microseconds' => '2026-01-02 03:04:05.123456+00:00',
            'postgres_offset' => '2026-01-02 03:04:05+00',
            'offset_minutes' => '2026-01-02 03:04:05+05:30',
            'compact_offset' => '2026-01-02 03:04:05+0530',
            'max_offset' => '2026-01-02 03:04:05+15:59',
            'offset_hour_overflow' => '2026-01-02 03:04:05+16:00',
            'offset_minute_overflow' => '2026-01-02 03:04:05+00:60',
            'utc_z' => '2026-01-02 03:04:05Z',
            'naive' => '2026-01-02 03:04:05',
            'too_precise' => '2026-01-02 03:04:05.1234567+00:00',
            'invalid_date' => '2026-02-30 03:04:05+00:00',
        ]);

        expect($row->dateTime('microseconds')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.123456+00:00');
        expect($row->dateTime('postgres_offset')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.000000+00:00');
        expect($row->dateTime('offset_minutes')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.000000+05:30');
        expect($row->dateTime('compact_offset')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.000000+05:30');
        expect($row->dateTime('max_offset')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.000000+15:59');
        expect(static fn() => $row->dateTime('offset_hour_overflow'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->dateTime('offset_minute_overflow'))->toThrow(UnexpectedValueException::class);
        expect($row->dateTime('utc_z')->format('Y-m-d H:i:s.uP'))->toBe('2026-01-02 03:04:05.000000+00:00');
        expect(static fn() => $row->dateTime('naive'))->toThrow(UnexpectedValueException::class, 'explicit timezone');
        expect(static fn() => $row->dateTime('too_precise'))->toThrow(UnexpectedValueException::class);
        expect(static fn() => $row->dateTime('invalid_date'))->toThrow(UnexpectedValueException::class);
    }),

    test('dateTime round-trips the default DateTimeEncoder representation', static function (): void {
        $instant = new DateTimeImmutable('2026-01-02 03:04:05.123456+05:30');
        $encoded = new DateTimeEncoder()->encode($instant)?->value;
        expect($encoded)->toBe('2026-01-01 21:34:05.123456+00:00');

        $decoded = new Row(['encoded' => $encoded])->dateTime('encoded');
        expect($decoded->format('Y-m-d H:i:s.uP'))->toBe($encoded);
        expect($decoded->getTimestamp())->toBe($instant->getTimestamp());
    }),

    test('backed enums decode through their strict backing representation', static function (): void {
        $row = new Row([
            'status' => 'published',
            'integer_status' => '1',
            'unknown' => 'archived',
            'null' => null,
        ]);

        expect($row->enum('status', RowStringStatus::class))->toBe(RowStringStatus::Published);
        expect($row->enum('integer_status', RowIntegerStatus::class))->toBe(RowIntegerStatus::Enabled);
        expect($row->enumOrNull('null', RowStringStatus::class))->toBe(null);
        expect(static fn() => $row->enum('unknown', RowStringStatus::class))
            ->toThrow(UnexpectedValueException::class, 'Unexpected backing value in column "unknown"');
        expect(static fn() => $row->enumOrNull('unknown', RowStringStatus::class))->toThrow(UnexpectedValueException::class);
    }),
];
