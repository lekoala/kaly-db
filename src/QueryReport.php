<?php

declare(strict_types=1);

namespace Kaly\Db;

/**
 * Immutable facts for a set of observed query events.
 *
 * The report intentionally applies no budget and raises no failure. Readers
 * interpret these facts as suspicions, not as proof that a repetition is a bug.
 * SQL is classified only by its first keyword; there is deliberately no SQL
 * parser. `WITH` is counted as a read even though a database-specific data-
 * modifying CTE can be a write, so applications using that form should read
 * the shape list rather than relying only on totals.
 */
final readonly class QueryReport
{
    /**
     * @param list<QueryEvent> $events
     * @param list<QueryShapeReport> $shapes
     */
    private function __construct(
        private array $events,
        private array $shapes,
    ) {}

    /**
     * @internal
     * @param list<QueryEvent> $events
     */
    public static function fromEvents(array $events): self
    {
        /** @var array<string, array{sql:string,executions:int,reads:int,writes:int,failures:int,duration:float,fingerprinted:int,fingerprints:array<string,int>}> $groups */
        $groups = [];

        foreach ($events as $event) {
            $sql = trim($event->sql);
            if (!isset($groups[$sql])) {
                $groups[$sql] = [
                    'sql' => $sql,
                    'executions' => 0,
                    'reads' => 0,
                    'writes' => 0,
                    'failures' => 0,
                    'duration' => 0.0,
                    'fingerprinted' => 0,
                    'fingerprints' => [],
                ];
            }

            ++$groups[$sql]['executions'];
            $operation = self::operation($sql);
            if ($operation === 'read') {
                ++$groups[$sql]['reads'];
            } elseif ($operation === 'write') {
                ++$groups[$sql]['writes'];
            }
            if ($event->error !== null) {
                ++$groups[$sql]['failures'];
            }
            $groups[$sql]['duration'] += $event->durationMs;

            if ($event->parameterFingerprint !== null) {
                ++$groups[$sql]['fingerprinted'];
                $fingerprint = $event->parameterFingerprint;
                $groups[$sql]['fingerprints'][$fingerprint] = ($groups[$sql]['fingerprints'][$fingerprint] ?? 0) + 1;
            }
        }

        $shapes = [];
        foreach ($groups as $group) {
            $duplicateExecutions = 0;
            $maxIdenticalExecutions = 0;
            foreach ($group['fingerprints'] as $identicalExecutions) {
                $duplicateExecutions += $identicalExecutions - 1;
                $maxIdenticalExecutions = max($maxIdenticalExecutions, $identicalExecutions);
            }

            $shapes[] = new QueryShapeReport(
                sql: $group['sql'],
                executions: $group['executions'],
                readExecutions: $group['reads'],
                writeExecutions: $group['writes'],
                failedExecutions: $group['failures'],
                durationMs: $group['duration'],
                fingerprintedExecutions: $group['fingerprinted'],
                distinctParameterSets: count($group['fingerprints']),
                duplicateExecutions: $duplicateExecutions,
                maxIdenticalExecutions: $maxIdenticalExecutions,
            );
        }

        usort($shapes, static function (QueryShapeReport $left, QueryShapeReport $right): int {
            return $right->executions <=> $left->executions ?: $right->durationMs <=> $left->durationMs ?: $left->sql <=> $right->sql;
        });

        return new self($events, $shapes);
    }

    public function queryCount(): int
    {
        return count($this->events);
    }

    public function readCount(): int
    {
        $count = 0;
        foreach ($this->shapes as $shape) {
            $count += $shape->readExecutions;
        }
        return $count;
    }

    public function writeCount(): int
    {
        $count = 0;
        foreach ($this->shapes as $shape) {
            $count += $shape->writeExecutions;
        }
        return $count;
    }

    public function failedCount(): int
    {
        $count = 0;
        foreach ($this->shapes as $shape) {
            $count += $shape->failedExecutions;
        }
        return $count;
    }

    public function durationMs(): float
    {
        $duration = 0.0;
        foreach ($this->events as $event) {
            $duration += $event->durationMs;
        }
        return $duration;
    }

    public function fingerprintedQueryCount(): int
    {
        $count = 0;
        foreach ($this->events as $event) {
            if ($event->parameterFingerprint !== null) {
                ++$count;
            }
        }
        return $count;
    }

    /** @return list<QueryEvent> */
    public function events(): array
    {
        return $this->events;
    }

    /** @return list<QueryShapeReport> */
    public function sqlShapes(): array
    {
        return $this->shapes;
    }

    /**
     * Read shapes executed several times with more than one distinct parameter set.
     * This is a potential repeated-read/N+1 signal, not a verdict.
     *
     * @return list<QueryShapeReport>
     */
    public function repeatedReads(): array
    {
        return array_values(array_filter(
            $this->shapes,
            static fn(QueryShapeReport $shape): bool => $shape->readExecutions > 1 && $shape->distinctParameterSets > 1,
        ));
    }

    /**
     * Read shapes with at least one exact SQL-plus-parameter execution repeated.
     * Writes observed between those reads are not interpreted by this fact.
     *
     * @return list<QueryShapeReport>
     */
    public function duplicateReads(): array
    {
        return array_values(array_filter(
            $this->shapes,
            static fn(QueryShapeReport $shape): bool => $shape->readExecutions > 1 && $shape->duplicateExecutions > 0,
        ));
    }

    /** @return 'read'|'write'|'other' */
    private static function operation(string $sql): string
    {
        $match = [];
        if (preg_match('/\A[\s(]*+([A-Za-z]+)/', $sql, $match) !== 1) {
            return 'other';
        }

        return match (strtoupper($match[1])) {
            'SELECT', 'WITH', 'SHOW', 'EXPLAIN', 'DESCRIBE', 'VALUES', 'TABLE' => 'read',
            'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'REPLACE', 'TRUNCATE' => 'write',
            default => 'other',
        };
    }
}
