<?php

declare(strict_types=1);

use Kaly\Db\DateTimeEncoder;
use Kaly\Db\Internal\NonNullKeyParameter;
use Kaly\Db\Internal\ParameterBinder;
use Kaly\Db\Parameter;
use Kaly\Db\ParameterEncoder;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

enum Status: string
{
    case Draft = 'draft';
}

enum Priority: int
{
    case High = 1;
}

return [
    test('scalar binding is explicit', static function (): void {
        $binder = new ParameterBinder();
        foreach ([
            [null,  PDO::PARAM_NULL],
            [false, PDO::PARAM_BOOL],
            [0,     PDO::PARAM_INT],
            ['0',   PDO::PARAM_STR],
        ] as [$value, $type]) {
            expect($binder->encode($value)->type)->toBe($type);
            expect($binder->encode($value)->value)->toBe($value);
        }
        expect($binder->encode(Status::Draft)->value)->toBe('draft');
        expect($binder->encode(Priority::High)->type)->toBe(PDO::PARAM_INT);
        expect($binder->encode(Priority::High)->value)->toBe(1);
        expect($binder->encode(1.25)->value)->toBe('1.25');
        expect($binder->encode(Parameter::lob("a\0b"))->type)->toBe(PDO::PARAM_LOB);
    }),

    test('JSON parameters bind as text and preserve zero fractions', static function (): void {
        $binder = new ParameterBinder();
        $json = $binder->encode(Parameter::json(['x' => 0.0]));
        expect($json->value)->toBe('{"x":0.0}');
        expect($json->type)->toBe(PDO::PARAM_STR);
        expect($binder->encode(Parameter::json(null))->value)->toBe('null');
        expect(static fn() => Parameter::json(NAN))->toThrow(JsonException::class);
        expect(static fn() => Parameter::json("\xFF"))->toThrow(JsonException::class);
    }),
    test('ambiguous values are rejected', static function (): void {
        $binder = new ParameterBinder();
        foreach ([[], new stdClass(), new DateTimeImmutable(), INF, NAN] as $value) {
            expect(static fn() => $binder->encode($value))->toThrow(InvalidArgumentException::class);
        }
        try {
            $binder->encode(new DateTimeImmutable());
        } catch (InvalidArgumentException $e) {
            expect(str_contains($e->getMessage(), 'DateTimeEncoder'))->toBe(true);
        }
        // @mago-expect analysis:invalid-argument
        expect(static fn() => Parameter::lob(123))->toThrow(InvalidArgumentException::class);
    }),
    test('datetime conversion is opt-in and does not mutate input', static function (): void {
        $time = new DateTime('2026-01-02T03:04:05.123456+01:00');
        $binder = new ParameterBinder([new DateTimeEncoder()]);
        expect($binder->encode($time)->value)->toBe('2026-01-02 02:04:05.123456+00:00');
        expect($time->format('H:i:s'))->toBe('03:04:05');
    }),
    test('extension encoder can handle an application object', static function (): void {
        $encoder = new class implements ParameterEncoder {
            public function encode(object $value): ?Parameter
            {
                return $value instanceof stdClass ? Parameter::text('custom') : null;
            }
        };
        expect(new ParameterBinder([$encoder])->encode(new stdClass())->value)->toBe('custom');
    }),
    test('encoders precede the backed enum fallback', static function (): void {
        $encoder = new class implements ParameterEncoder {
            public function encode(object $value): ?Parameter
            {
                return $value instanceof Status ? Parameter::text('custom-status') : null;
            }
        };
        expect(new ParameterBinder([$encoder])->encode(Status::Draft)->value)->toBe('custom-status');
        expect(new ParameterBinder()->encode(Status::Draft)->value)->toBe('draft');
    }),
    test('non-null key parameters reject null after parameter encoding', static function (): void {
        $encoder = new class implements ParameterEncoder {
            public function encode(object $value): ?Parameter
            {
                return $value instanceof stdClass ? Parameter::null() : null;
            }
        };
        $binder = new ParameterBinder([$encoder]);
        expect($binder->encode(new NonNullKeyParameter('key'))->value)->toBe('key');
        expect(static fn() => $binder->encode(new NonNullKeyParameter(Parameter::null())))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $binder->encode(new NonNullKeyParameter(new stdClass())))->toThrow(InvalidArgumentException::class);
    }),
    test('encoder lists and closed LOB streams are rejected', static function (): void {
        $encoder = new class implements ParameterEncoder {
            public function encode(object $value): ?Parameter
            {
                return null;
            }
        };
        // @mago-expect analysis:invalid-argument
        expect(static fn() => new ParameterBinder(['encoder' => $encoder]))->toThrow(InvalidArgumentException::class);
        // @mago-expect analysis:possibly-invalid-argument
        expect(static fn() => new ParameterBinder([new stdClass()]))->toThrow(InvalidArgumentException::class);

        $stream = fopen('php://temp', 'rb+');
        expect(is_resource($stream))->toBe(true);
        $parameter = Parameter::lob($stream);
        fclose($stream);
        expect(static fn() => new ParameterBinder()->encode($parameter))->toThrow(InvalidArgumentException::class);
    }),
];
