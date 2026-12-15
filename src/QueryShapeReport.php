<?php

declare(strict_types=1);

namespace Kaly\Db;

/**
 * Aggregated facts for one exact SQL shape, after trimming surrounding whitespace only.
 *
 * `distinctParameterSets` counts only events carrying a fingerprint. A zero or
 * low value does not prove that parameters were identical when some executions
 * were not fingerprinted; inspect `fingerprintedExecutions` first.
 * `duplicateExecutions` counts executions after the first identical parameter
 * set, so seven identical executions produce six duplicates.
 */
final readonly class QueryShapeReport
{
    /** @internal Instances are produced by QueryReport. */
    public function __construct(
        public string $sql,
        public int $executions,
        public int $readExecutions,
        public int $writeExecutions,
        public int $failedExecutions,
        public float $durationMs,
        public int $fingerprintedExecutions,
        public int $distinctParameterSets,
        public int $duplicateExecutions,
        public int $maxIdenticalExecutions,
    ) {}
}
