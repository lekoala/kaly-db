<?php

declare(strict_types=1);

/**
 * Concurrent read-then-write transactions on one SQLite file in WAL mode.
 *
 * Usage: php sqlite-concurrency.php <mode>
 * Starts WORKERS processes and prints one JSON object.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Kaly\Db\Database;

const WORKERS = 8;

const ITERATIONS = 200;

const MODES = ['deferred-read-then-write', 'exec-begin-immediate', 'deferred-write-first', 'kalydb-attribute-immediate'];

$mode = $argv[1] ?? '';
if (!in_array($mode, MODES, true)) {
    fwrite(STDERR, 'Modes: ' . implode(', ', MODES) . "\n");
    exit(2);
}

/** Runs ITERATIONS transactions and prints {ok, errors} or {unsupported}. */
function worker(string $mode, string $path): void
{
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10];
    if ($mode === 'kalydb-attribute-immediate') {
        if (PHP_VERSION_ID < 80_500) {
            echo json_encode(['unsupported' => true]), "\n";
            return;
        }
        // PHP 8.5 constants, resolved at run time: the analysis targets the PHP 8.4 baseline.
        $options[(int) constant('Pdo\Sqlite::ATTR_TRANSACTION_MODE')] = constant('Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE');
    }
    $pdo = new PDO('sqlite:' . $path, options: $options);
    $db = new Database($pdo);
    $readThenWrite = static function (Database $tx): void {
        $value = $tx->fetchValue('SELECT v FROM counter');
        $tx->execute('UPDATE counter SET v = ?', [(int) $value + 1]);
    };
    $ok = 0;
    $errors = [];
    for ($i = 0; $i < ITERATIONS; ++$i) {
        try {
            if ($mode === 'exec-begin-immediate') {
                // Outside beginTransaction(): this cannot be combined with transactional().
                $pdo->exec('BEGIN IMMEDIATE');
                $readThenWrite($db);
                $pdo->exec('COMMIT');
            } elseif ($mode === 'deferred-write-first') {
                $db->transactional(static function (Database $tx): void {
                    $tx->execute('UPDATE counter SET v = v + 1');
                    $tx->execute('INSERT INTO log (w) VALUES (1)');
                });
            } else {
                $db->transactional($readThenWrite);
            }
            ++$ok;
        } catch (PDOException $error) {
            $errors[$error->getMessage()] = ($errors[$error->getMessage()] ?? 0) + 1;
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
    echo json_encode(['ok' => $ok, 'errors' => $errors]), "\n";
}

if (($argv[2] ?? '') === 'worker') {
    worker($mode, $argv[3] ?? '');
    exit();
}

$path = sys_get_temp_dir() . '/kaly-db-bench-' . bin2hex(random_bytes(4)) . '.sqlite';
$setup = new Database(new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
$setup->execute('PRAGMA journal_mode = WAL');
$setup->execute('CREATE TABLE counter (v INTEGER NOT NULL)');
$setup->execute('INSERT INTO counter VALUES (0)');
$setup->execute('CREATE TABLE log (w INTEGER)');

$started = hrtime(true);
$outputs = [];
$processes = [];
for ($w = 0; $w < WORKERS; ++$w) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, $mode, 'worker', $path], [1 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Could not start a worker');
    }
    $processes[] = $process;
    $outputs[] = $pipes[1] ?? throw new RuntimeException('Could not read a worker');
}
$ok = 0;
$errors = [];
$unsupported = false;
foreach ($outputs as $w => $output) {
    /** @var array{ok?:int,errors?:array<string,int>,unsupported?:bool} $result */
    $result = json_decode((string) stream_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
    proc_close($processes[$w]);
    $unsupported = $unsupported || ($result['unsupported'] ?? false);
    $ok += $result['ok'] ?? 0;
    foreach ($result['errors'] ?? [] as $message => $count) {
        $errors[$message] = ($errors[$message] ?? 0) + $count;
    }
}
$counter = (int) $setup->fetchValue('SELECT v FROM counter');
echo
    json_encode([
        'php' => PHP_VERSION,
        'sqlite' => $setup->fetchValue('SELECT sqlite_version()'),
        'mode' => $mode,
        'unsupported' => $unsupported,
        'transactions' => WORKERS * ITERATIONS,
        'ok' => $ok,
        'lost_updates' => $ok - $counter,
        'ms' => (hrtime(true) - $started) / 1e6,
        'errors' => $errors,
    ]),
    "\n";
unset($setup);
@unlink($path);
