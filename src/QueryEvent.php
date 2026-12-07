<?php

declare(strict_types=1);

namespace Kaly\Db;

use Throwable;

/** Measures prepare/bind/execute, not fetching or mapping. No parameter values. */
final readonly class QueryEvent
{
    public function __construct(
        public string $sql,
        public float $durationMs,
        public ?Throwable $error,
    ) {}
}
