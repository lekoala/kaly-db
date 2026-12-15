<?php

declare(strict_types=1);

namespace Kaly\Db;

use Throwable;

/**
 * Measures prepare/bind/execute after connection resolution, or whole-script execution for executeScript()/executeFile().
 * No parameter values. An optional fingerprint only identifies equality of the encoded parameter set within this process.
 */
final readonly class QueryEvent
{
    public function __construct(
        public string $sql,
        public float $durationMs,
        public ?Throwable $error,
        public ?string $parameterFingerprint = null,
    ) {}
}
