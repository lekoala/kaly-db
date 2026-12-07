<?php

declare(strict_types=1);

namespace Kaly\Db;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** Opt-in policy: UTC with microseconds and offset by default. */
final readonly class DateTimeEncoder implements ParameterEncoder
{
    public function __construct(
        private string $format = 'Y-m-d H:i:s.uP',
        private DateTimeZone $timezone = new DateTimeZone('UTC'),
    ) {}

    public function encode(object $value): ?Parameter
    {
        if (!$value instanceof DateTimeInterface) {
            return null;
        }
        return Parameter::text(DateTimeImmutable::createFromInterface($value)->setTimezone($this->timezone)->format($this->format));
    }
}
