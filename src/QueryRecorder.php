<?php

declare(strict_types=1);

namespace Kaly\Db;

use LogicException;
use Throwable;

/**
 * Collects QueryEvent facts without applying a policy.
 *
 * Events are added to every capture active when they are emitted. A parent
 * capture therefore remains inclusive: transactions, nested captures or fixture
 * scopes never erase its evidence. Lifetime worker retention is opt-in because
 * an always-on buffer would otherwise grow with every query of a long worker.
 */
final class QueryRecorder
{
    /** @var list<QueryEvent> */
    private array $events = [];

    /** @var list<QueryCapture> */
    private array $captures = [];

    public function __construct(
        private readonly bool $retainLifetimeEvents = false,
    ) {}

    /** Observation callback suitable for Database's observer argument. */
    public function record(QueryEvent $event): void
    {
        if ($this->retainLifetimeEvents) {
            $this->events[] = $event;
        }

        foreach ($this->captures as $capture) {
            $capture->add($event);
        }
    }

    /** Capture the events emitted by one operation. The operation return value is intentionally not part of the report. */
    public function capture(callable $operation): QueryReport
    {
        $capture = $this->open();

        try {
            $operation();
        } catch (Throwable $failure) {
            $capture->close();
            throw $failure;
        }

        return $capture->close();
    }

    public function open(): QueryCapture
    {
        $capture = new QueryCapture($this);
        $this->captures[] = $capture;

        return $capture;
    }

    /** Facts observed since construction or the last reset(), including events outside named captures. */
    public function report(): QueryReport
    {
        if (!$this->retainLifetimeEvents) {
            throw new LogicException('Lifetime query events are not retained; use capture()/open() or enable retainLifetimeEvents');
        }

        return QueryReport::fromEvents($this->events);
    }

    public function reset(): void
    {
        $this->events = [];
    }

    /**
     * @internal
     * @param list<QueryEvent> $events
     */
    public function finish(QueryCapture $capture, array $events): QueryReport
    {
        foreach ($this->captures as $index => $active) {
            if ($active === $capture) {
                unset($this->captures[$index]);
                $this->captures = array_values($this->captures);

                return QueryReport::fromEvents($events);
            }
        }

        throw new LogicException('Query capture is not active on this recorder');
    }
}
