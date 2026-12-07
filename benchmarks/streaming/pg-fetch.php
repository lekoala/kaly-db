<?php

declare(strict_types=1);

/**
 * One PostgreSQL fetch measurement per process (Linux only): VmHWM is monotonic,
 * so each mode needs a fresh process.
 *
 * Usage: php pg-fetch.php <mode> [rows]
 * Prints one JSON object.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Kaly\Db\Database;

const MODES = [
    'pdo-buffered',
    'kalydb-buffered',
    'pdo-prefetch0-statement',
    'pdo-prefetch0-connection',
    'kalydb-prefetch0-connection',
    'declare-fetch-1000',
];

/** Resident memory in KiB from /proc/self/status: VmRSS now, VmHWM peak since start. */
function procKb(string $field): int
{
    $m = [];
    preg_match('/^' . $field . ':\s+(\d+) kB/m', (string) file_get_contents('/proc/self/status'), $m);
    return (int) ($m[1] ?? throw new RuntimeException("No {$field} in /proc/self/status"));
}

$mode = $argv[1] ?? '';
$rows = (int) ($argv[2] ?? 1_000_000);
if (!in_array($mode, MODES, true)) {
    fwrite(STDERR, 'Modes: ' . implode(', ', MODES) . "\n");
    exit(2);
}
$sql = "SELECT g, repeat('x', 100) AS pad FROM generate_series(1, {$rows}) g";
$pdo = new PDO((string) getenv('PG_DSN'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
if (str_ends_with($mode, 'prefetch0-connection')) {
    $pdo->setAttribute(PDO::ATTR_PREFETCH, 0); // returns false and changes nothing on PHP 8.4
}
$db = new Database($pdo);

// Baseline after connecting. VmHWM is the process peak, including libpq's result buffer,
// which memory_get_peak_usage() cannot see. The delta is 0 when fetching never exceeds
// the peak already reached by startup.
$baseline = procKb('VmRSS');
$started = hrtime(true);
$executed = null;
$first = null;
$count = 0;
$seen = static function () use (&$first, &$count, $started): void {
    $first ??= (hrtime(true) - $started) / 1e6;
    ++$count;
};

if (str_starts_with($mode, 'pdo-')) {
    $statement = $pdo->prepare($sql, $mode === 'pdo-prefetch0-statement' ? [PDO::ATTR_PREFETCH => 0] : []);
    $statement->execute();
    $executed = (hrtime(true) - $started) / 1e6;
    while ($statement->fetch(PDO::FETCH_ASSOC) !== false) {
        $seen();
    }
    $statement->closeCursor();
} elseif (str_starts_with($mode, 'kalydb-')) {
    $rowsIterator = $db->iterate($sql);
    $executed = (hrtime(true) - $started) / 1e6;
    foreach ($rowsIterator as $_) {
        $seen();
    }
} else {
    // Bounded memory on any PHP version: an explicit server cursor, read in batches.
    $db->transactional(static function (Database $tx) use ($sql, $seen, &$executed, $started): void {
        $tx->execute("DECLARE kaly_bench NO SCROLL CURSOR FOR {$sql}");
        $executed = (hrtime(true) - $started) / 1e6;
        do {
            $batch = $tx->fetchAll('FETCH 1000 FROM kaly_bench');
            array_walk($batch, static fn() => $seen());
        } while ($batch !== []);
        $tx->execute('CLOSE kaly_bench');
    });
}

echo
    json_encode([
        'php' => PHP_VERSION,
        'mode' => $mode,
        'rows' => $count,
        'execute_ms' => $executed,
        'first_row_ms' => $first,
        'total_ms' => (hrtime(true) - $started) / 1e6,
        'peak_rss_mib' => (procKb('VmHWM') - $baseline) / 1024,
        'vmhwm_mib' => procKb('VmHWM') / 1024,
        'php_peak_mib' => memory_get_peak_usage(true) / 1_048_576,
    ]),
    "\n";
