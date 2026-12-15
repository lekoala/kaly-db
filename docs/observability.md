# Observing queries

Observation is optional and never changes query results. It records facts around statements executed through `Database`; it is not a complete database activity monitor.

```php
use Kaly\Db\QueryEvent;

$db = Database::connect($dsn, observer: static function (QueryEvent $event): void {
    // $event->sql, $event->durationMs, $event->error
});
```

One event per executed prepared statement. `executeScript()` and `executeFile()` emit one event for the whole script (the file contents, for `executeFile()`) because kaly-db does not split SQL. Durations measure statement/script preparation, binding and execution after the lazy connection has been resolved; connection failures, and `executeFile()` failures to read the file, themselves emit no event. Parameter values are never included. An exception thrown by the observer never changes the query result. SQL text and error messages may still contain sensitive data: redact before logging.

`QueryRecorder` turns those events into facts without applying a test policy:

```php
use Kaly\Db\QueryRecorder;

$recorder = new QueryRecorder();
$db = Database::connect(
    $dsn,
    observer: $recorder->record(...),
    parameterFingerprints: true,
);

$report = $recorder->capture(function () use ($service): void {
    $service->orderSummary(42);
});

$report->queryCount();
$report->readCount();
$report->writeCount();
$report->otherCount();
$report->failedCount();
$report->durationMs();
$report->repeatedReads();  // same read shape with distinct parameter sets
$report->duplicateReads(); // same read shape and same parameter set repeated
```

Parameter fingerprints are opt-in because they derive from bound input. They are HMAC digests of the values actually encoded for PDO, keyed by random process-local material: values are never exposed, and fingerprints are not stable across processes. Named parameters are canonicalized independently of array order, positional parameters keep their order, scalar/PDO types remain distinct and custom encoders are respected. LOB streams are identified by their resource identity without consuming them; the fingerprint cannot compare stream contents. No fingerprint is calculated when the option is disabled, and script events have no parameters.

`capture()` measures one operation; `open()`/`close()` supports HTTP or resource-scoped measurements. Nested captures are inclusive, so a transaction or inner measurement never erases evidence from its parent. The recorder keeps facts only: repetition is a suspicion, not proof of an N+1 bug, and budgets/assertions belong to the caller.

Lifetime worker retention is opt-in because an always-on buffer would grow with every query of a long worker. By default the recorder only feeds active captures. Pass `retainLifetimeEvents: true` to use `report()` for worker facts and `reset()` when that buffer should start over; without that option `report()` fails explicitly instead of producing an empty report that could be misread.

SQL shapes are grouped after `trim()` only. Read/write classification looks at the first keyword after ordinary introductory line or block comments rather than parsing SQL; vendor executable comments are not interpreted. `otherCount()` completes the totals (`queryCount() === readCount() + writeCount() + otherCount()`), and a non-zero value is a signal to inspect `sqlShapes()` when a budget depends on precise read/write counts. A script remains one event even when its trusted script contains several statements; the whole script is classified by its first keyword, so later statements do not change that classification.

Repeated-read facts depend on fingerprint coverage. Compare `fingerprintedQueryCount()` with `queryCount()` before interpreting an empty `repeatedReads()` or `duplicateReads()` result as the absence of a problem; scripts have no parameters and therefore no fingerprints.

Observation is bounded to statements and scripts executed through `Database`. Direct use of `pdo()`, physical connection establishment, transaction control and later cursor consumption are not separate query events. Transaction-control SQL such as `SAVEPOINT` executed through `execute()` is observed as one `other` statement, but calls made directly on the native handle remain invisible. Durations measure the prepare/bind/execute boundary, not necessarily the time needed to consume every row from a cursor.
