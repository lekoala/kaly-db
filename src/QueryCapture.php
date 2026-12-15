<?php

declare(strict_types=1);

namespace Kaly\Db;

use LogicException;

/**
 * One open measurement scope returned by QueryRecorder::open().
 * Close it exactly once; nested and overlapping scopes all observe the events emitted while they are active.
 */
final class QueryCapture
{
    /** @var list<QueryEvent>|null */
    private ?array $events = [];

    /** @internal Use QueryRecorder::open(). */
    public function __construct(
        private readonly QueryRecorder $recorder,
    ) {}

    /** @internal */
    public function add(QueryEvent $event): void
    {
        if ($this->events !== null) {
            $this->events[] = $event;
        }
    }

    public function close(): QueryReport
    {
        if ($this->events === null) {
            throw new LogicException('Query capture is already closed');
        }

        $events = $this->events;
        $this->events = null;

        return $this->recorder->finish($this, $events);
    }
}
