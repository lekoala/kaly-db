<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Internal\ParameterBinder;
use Kaly\Db\Internal\ParameterFingerprint;
use Kaly\Db\Parameter;
use Kaly\Db\ParameterEncoder;
use Kaly\Db\QueryEvent;
use Kaly\Db\QueryRecorder;
use Kaly\Db\QueryReport;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

function query_diagnostics_sqlite_database(?Closure $observer = null, bool $parameterFingerprints = false): Database
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return new Database($pdo, observer: $observer, parameterFingerprints: $parameterFingerprints);
}

return [
    test('parameter fingerprints are opt-in and canonicalize named parameter order', static function (): void {
        $events = [];
        $db = query_diagnostics_sqlite_database(static function (QueryEvent $event) use (&$events): void {
            $events[] = $event;
        }, true);

        $db->perform('SELECT :id AS id, :name AS name', ['id' => 1, 'name' => 'Ada']);
        $db->perform('SELECT :id AS id, :name AS name', ['name' => 'Ada', 'id' => 1]);
        $db->perform('SELECT :id AS id, :name AS name', ['id' => 2, 'name' => 'Ada']);
        $db->executeScript('SELECT 1');

        expect(count($events))->toBe(4);
        expect($events[0]->parameterFingerprint)->notToBe(null);
        expect($events[0]->parameterFingerprint)->toBe($events[1]->parameterFingerprint);
        expect($events[0]->parameterFingerprint)->notToBe($events[2]->parameterFingerprint);
        expect($events[3]->parameterFingerprint)->toBe(null);

        $plainEvents = [];
        $plain = query_diagnostics_sqlite_database(static function (QueryEvent $event) use (&$plainEvents): void {
            $plainEvents[] = $event;
        });
        $plain->perform('SELECT ?', [1]);
        expect($plainEvents[0]->parameterFingerprint)->toBe(null);
    }),

    test('parameter fingerprints preserve positional order and scalar types', static function (): void {
        $events = [];
        $db = query_diagnostics_sqlite_database(static function (QueryEvent $event) use (&$events): void {
            $events[] = $event;
        }, true);

        $db->perform('SELECT ?, ?', [1, '1']);
        $db->perform('SELECT ?, ?', ['1', 1]);
        $db->perform('SELECT ?, ?', [1, 1]);
        $db->perform('SELECT ?, ?', [true, null]);

        expect(count($events))->toBe(4);
        expect($events[0]->parameterFingerprint)->notToBe($events[1]->parameterFingerprint);
        expect($events[0]->parameterFingerprint)->notToBe($events[2]->parameterFingerprint);
        expect($events[2]->parameterFingerprint)->notToBe($events[3]->parameterFingerprint);
    }),

    test('parameter fingerprints use custom encoders without consuming lob streams', static function (): void {
        $encoder = new class implements ParameterEncoder {
            public function encode(object $value): ?Parameter
            {
                return $value instanceof stdClass ? Parameter::text('encoded-secret') : null;
            }
        };
        $events = [];
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = new Database(
            $pdo,
            [$encoder],
            static function (QueryEvent $event) use (&$events): void {
                $events[] = $event;
            },
            true,
        );

        $db->perform('SELECT ?', [new stdClass()]);
        $db->perform('SELECT ?', [new stdClass()]);
        expect($events[0]->parameterFingerprint)->toBe($events[1]->parameterFingerprint);

        $stream = fopen('php://memory', 'rb+');
        expect(is_resource($stream))->toBe(true);
        fwrite($stream, 'lob-value');
        rewind($stream);
        $encodedLob = new ParameterBinder()->encode(Parameter::lob($stream));
        ParameterFingerprint::hash(['blob' => $encodedLob]);
        expect(ftell($stream))->toBe(0);
        $db->perform('SELECT ?', [Parameter::lob($stream)]);
        fclose($stream);
    }),

    test('query report separates repeated reads, duplicate reads, writes and failures', static function (): void {
        $recorder = new QueryRecorder();
        $db = query_diagnostics_sqlite_database($recorder->record(...), true);
        $db->executeScript(
            'CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT); CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT)',
        );
        foreach ([1, 2, 3] as $id) {
            $db->execute('INSERT INTO items (id, name) VALUES (?, ?)', [$id, 'item ' . $id]);
        }
        $db->execute('INSERT INTO settings (key, value) VALUES (?, ?)', ['color', 'blue']);

        $report = $recorder->capture(static function () use ($db): void {
            foreach ([1, 2, 3] as $id) {
                $db->fetchValue('SELECT name FROM items WHERE id = ?', [$id]);
            }
            foreach (['color', 'color', 'color'] as $key) {
                $db->fetchValue('SELECT value FROM settings WHERE key = ?', [$key]);
            }
            $db->execute('UPDATE settings SET value = ? WHERE key = ?', ['green', 'color']);
        });

        expect($report->queryCount())->toBe(7);
        expect($report->readCount())->toBe(6);
        expect($report->writeCount())->toBe(1);
        expect($report->otherCount())->toBe(0);
        expect($report->queryCount())->toBe($report->readCount() + $report->writeCount() + $report->otherCount());
        expect($report->failedCount())->toBe(0);
        expect($report->fingerprintedQueryCount())->toBe(7);
        expect($report->durationMs() >= 0.0)->toBe(true);

        $repeated = $report->repeatedReads();
        expect(count($repeated))->toBe(1);
        expect($repeated[0]->sql)->toBe('SELECT name FROM items WHERE id = ?');
        expect($repeated[0]->executions)->toBe(3);
        expect($repeated[0]->distinctParameterSets)->toBe(3);
        expect($repeated[0]->duplicateExecutions)->toBe(0);

        $duplicates = $report->duplicateReads();
        expect(count($duplicates))->toBe(1);
        expect($duplicates[0]->sql)->toBe('SELECT value FROM settings WHERE key = ?');
        expect($duplicates[0]->executions)->toBe(3);
        expect($duplicates[0]->distinctParameterSets)->toBe(1);
        expect($duplicates[0]->duplicateExecutions)->toBe(2);
        expect($duplicates[0]->maxIdenticalExecutions)->toBe(3);

        expect(count($report->sqlShapes()))->toBe(3);
    }),

    test('parameterless reads can repeat and failed executions remain facts', static function (): void {
        $recorder = new QueryRecorder();
        $db = query_diagnostics_sqlite_database($recorder->record(...), true);

        $report = $recorder->capture(static function () use ($db): void {
            $db->perform('SELECT 1');
            $db->perform('SELECT 1');
            try {
                $db->perform('SELECT * FROM missing_table');
            } catch (PDOException) {
                // The failure is part of the measured facts.
            }
        });

        expect($report->queryCount())->toBe(3);
        expect($report->failedCount())->toBe(1);
        expect($report->fingerprintedQueryCount())->toBe(2);
        $duplicates = $report->duplicateReads();
        expect(count($duplicates))->toBe(1);
        expect($duplicates[0]->sql)->toBe('SELECT 1');
        expect($duplicates[0]->distinctParameterSets)->toBe(1);
        expect($duplicates[0]->duplicateExecutions)->toBe(1);
    }),

    test('introductory comments do not hide ordinary read operations', static function (): void {
        $report = QueryReport::fromEvents([
            new QueryEvent("/* OrderRepository::findSummary */\nSELECT 1", 0.0, null),
            new QueryEvent("-- line comment\nSELECT 2", 0.0, null),
            new QueryEvent("# mysql line comment\nSELECT 3", 0.0, null),
            new QueryEvent("/* outer /* nested */ done */\nSELECT 4", 0.0, null),
            new QueryEvent('PRAGMA user_version', 0.0, null),
        ]);

        expect($report->queryCount())->toBe(5);
        expect($report->readCount())->toBe(4);
        expect($report->writeCount())->toBe(0);
        expect($report->otherCount())->toBe(1);
        expect($report->queryCount())->toBe($report->readCount() + $report->writeCount() + $report->otherCount());
    }),

    test('lifetime event retention is opt-in while captures remain self-contained', static function (): void {
        $recorder = new QueryRecorder();
        $db = query_diagnostics_sqlite_database($recorder->record(...), true);

        $db->perform('SELECT 1');
        $report = $recorder->capture(static function () use ($db): void {
            $db->perform('SELECT 2');
        });

        expect($report->queryCount())->toBe(1);
        expect(static fn() => $recorder->report())->toThrow(LogicException::class, 'Lifetime query events are not retained');
    }),

    test('captures are inclusive and independent of the opt-in recorder lifetime report', static function (): void {
        $recorder = new QueryRecorder(retainLifetimeEvents: true);
        $db = query_diagnostics_sqlite_database($recorder->record(...), true);

        $outer = $recorder->open();
        $db->perform('SELECT 1');
        $inner = $recorder->capture(static function () use ($db): void {
            $db->perform('SELECT 2');
        });
        $db->perform('SELECT 3');
        $outerReport = $outer->close();

        expect($inner->queryCount())->toBe(1);
        expect($outerReport->queryCount())->toBe(3);
        expect($recorder->report()->queryCount())->toBe(3);

        $recorder->reset();
        expect($recorder->report()->queryCount())->toBe(0);
        expect($outer->close(...))->toThrow(LogicException::class);
    }),

    test('capture closes when the measured operation fails', static function (): void {
        $recorder = new QueryRecorder(retainLifetimeEvents: true);
        $db = query_diagnostics_sqlite_database($recorder->record(...), true);
        $failure = new RuntimeException('operation failed');

        try {
            $recorder->capture(static function () use ($db, $failure): void {
                $db->perform('SELECT 1');
                throw $failure;
            });
        } catch (Throwable $actual) {
            expect($actual)->toBe($failure);
        }

        expect($recorder->report()->queryCount())->toBe(1);
        expect($recorder->capture(static fn() => null)->queryCount())->toBe(0);
    }),
];
