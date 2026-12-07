<?php

declare(strict_types=1);

/**
 * Runs the whole spike and prints Markdown: REPEAT fresh processes per fetch mode
 * (median, min-max), the lazy-fetch semantics, then the SQLite concurrency modes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Kaly\Db\Database;

$repeat = max(1, (int) (getenv('REPEAT') ?: 5));
$dir = __DIR__;

/**
 * @param list<string> $command
 * @return array<string,mixed>
 */
function runJson(array $command): array
{
    $output = shell_exec(implode(' ', array_map(escapeshellarg(...), $command)));
    /** @var array<string,mixed> */
    return json_decode((string) $output, true, flags: JSON_THROW_ON_ERROR);
}

function number(mixed $value): float
{
    return is_int($value) || is_float($value) ? (float) $value : throw new UnexpectedValueException('Expected a number');
}

function text(mixed $value): string
{
    return is_scalar($value) ? (string) $value : throw new UnexpectedValueException('Expected a scalar');
}

/** @param non-empty-list<float> $values */
function median(array $values): float
{
    sort($values);
    $middle = intdiv(count($values), 2);
    return (count($values) % 2) === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/** @param non-empty-list<array<string,mixed>> $runs */
function summary(array $runs, string $key): string
{
    $values = array_map(static fn(array $run): float => number($run[$key] ?? null), $runs);
    return sprintf('%.1f (%.1f-%.1f)', median($values), min($values), max($values));
}

$server = new Database(new PDO((string) getenv('PG_DSN'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
printf(
    "PHP %s, PostgreSQL %s, %d runs per mode, 1,000,000 rows of ~110 bytes, medians (min-max)\n\n",
    PHP_VERSION,
    text($server->fetchValue('SHOW server_version')),
    $repeat,
);
unset($server);

echo "| Mode | RSS growth above baseline (MiB) | Process peak RSS (MiB) | PHP heap peak (MiB) | First row (ms) | Total (ms) |\n";
echo "|---|---|---|---|---|---|\n";
foreach ([
    'pdo-buffered',
    'kalydb-buffered',
    'pdo-prefetch0-statement',
    'pdo-prefetch0-connection',
    'kalydb-prefetch0-connection',
    'declare-fetch-1000',
] as $mode) {
    $runs = [runJson([PHP_BINARY, "{$dir}/pg-fetch.php", $mode])];
    for ($i = 1; $i < $repeat; ++$i) {
        $runs[] = runJson([PHP_BINARY, "{$dir}/pg-fetch.php", $mode]);
    }
    printf(
        "| %s | %s | %s | %s | %s | %s |\n",
        $mode,
        summary($runs, 'peak_rss_mib'),
        summary($runs, 'vmhwm_mib'),
        summary($runs, 'php_peak_mib'),
        summary($runs, 'first_row_ms'),
        summary($runs, 'total_ms'),
    );
}

echo "\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$dir}/pg-semantics.php"));

echo "\n| SQLite mode | Committed | Failed | Lost updates | Time (ms) | Errors |\n|---|---|---|---|---|---|\n";
foreach (['deferred-read-then-write', 'exec-begin-immediate', 'deferred-write-first', 'kalydb-attribute-immediate'] as $mode) {
    $result = runJson([PHP_BINARY, "{$dir}/sqlite-concurrency.php", $mode]);
    if (($result['unsupported'] ?? false) === true) {
        printf("| %s | not available on PHP %s | | | | |\n", $mode, text($result['php'] ?? null));
        continue;
    }
    $transactions = (int) number($result['transactions'] ?? null);
    $ok = (int) number($result['ok'] ?? null);
    printf(
        "| %s (SQLite %s) | %d/%d | %d | %d | %.0f | %s |\n",
        $mode,
        text($result['sqlite'] ?? null),
        $ok,
        $transactions,
        $transactions - $ok,
        (int) number($result['lost_updates'] ?? null),
        number($result['ms'] ?? null),
        ($result['errors'] ?? []) === [] ? '' : json_encode($result['errors']),
    );
}
