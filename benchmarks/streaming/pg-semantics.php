<?php

declare(strict_types=1);

/**
 * PostgreSQL lazy-fetch behavior, as observed. Prints one line per check.
 * Usage: php pg-semantics.php
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Kaly\Db\Database;

const SQL = 'SELECT g FROM generate_series(1, 100000) g';

function connect(): PDO
{
    return new PDO((string) getenv('PG_DSN'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function attempt(callable $operation): string
{
    try {
        return var_export($operation(), true);
    } catch (Throwable $error) {
        return $error::class . ': ' . $error->getMessage();
    }
}

/** Reads one row, runs another query on the same connection, then drains the first cursor. */
function interleave(PDO $pdo, array $statementOptions): string
{
    $statement = $pdo->prepare(SQL, $statementOptions);
    $statement->execute();
    $statement->fetch(PDO::FETCH_NUM);
    $other = attempt(static fn() => new Database($pdo)->fetchValue('SELECT 42'));
    $rest = 0;
    $end = attempt(static function () use ($statement, &$rest): string {
        while ($statement->fetch(PDO::FETCH_NUM) !== false) {
            ++$rest;
        }
        return 'fetch() returned false';
    });
    return sprintf('rows=%d/100000 other-query=%s end=%s errorInfo=%s', 1 + $rest, $other, $end, json_encode($statement->errorInfo()));
}

function check(string $label, string $outcome): void
{
    printf("%s | %-58s | %s\n", PHP_VERSION, $label, $outcome);
}

$pdo = connect();
check('setAttribute(ATTR_PREFETCH, 0) on the connection', attempt(static fn() => $pdo->setAttribute(PDO::ATTR_PREFETCH, 0)));
check('getAttribute(ATTR_PREFETCH)', attempt(static fn() => $pdo->getAttribute(PDO::ATTR_PREFETCH)));

check('interleave: buffered (default)', interleave(connect(), []));
check('interleave: prefetch 0 on the statement', interleave(connect(), [PDO::ATTR_PREFETCH => 0]));
$lazy = connect();
$lazy->setAttribute(PDO::ATTR_PREFETCH, 0);
check('interleave: prefetch 0 on the connection', interleave($lazy, []));
$lazy = connect();
$lazy->setAttribute(PDO::ATTR_PREFETCH, 0);
check('interleave: connection 0, statement prefetch 1', interleave($lazy, [PDO::ATTR_PREFETCH => 1]));
$lazy = connect();
$lazy->setAttribute(PDO::ATTR_PREFETCH, 0);
check('interleave: connection 0, statement prefetch 100', interleave($lazy, [PDO::ATTR_PREFETCH => 100]));
$lazy = connect();
$lazy->setAttribute(PDO::ATTR_PREFETCH, 0);
$lazy->setAttribute(PDO::ATTR_PREFETCH, 100);
check('interleave: connection set to 0, then back to 100', interleave($lazy, []));

// Through kaly-db: a lazy connection, iterate() abandoned early, then the next query.
$lazy = connect();
$lazy->setAttribute(PDO::ATTR_PREFETCH, 0);
$db = new Database($lazy);
$rows = $db->iterate(SQL);
foreach ($rows as $index => $_) {
    if ($index === 9) {
        break;
    }
}
$started = hrtime(true);
unset($rows);
$destroyed = (hrtime(true) - $started) / 1e6;
check('kaly-db: iterate() abandoned after 10 rows, then a query', sprintf('destroy=%.1fms next=%s', $destroyed, attempt(
    static fn() => $db->fetchValue('SELECT 42'),
)));

$count = $db->transactional(static function (Database $tx): int {
    $count = 0;
    foreach ($tx->iterate(SQL) as $_) {
        ++$count;
    }
    $tx->execute('SELECT 1');
    return $count;
});
check('kaly-db: lazy iterate() consumed inside transactional()', "rows={$count}/100000, committed");
