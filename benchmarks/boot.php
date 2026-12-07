<?php

declare(strict_types=1);

require dirname(__DIR__) . '/tests/bootstrap.php';

use Kaly\Db\Database;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Benchmark requires pdo_sqlite; no result produced.\n");
    exit(1);
}
$pdo = PDO::connect('sqlite::memory:');
$db = new Database($pdo);
$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
$pdo->exec("INSERT INTO posts VALUES (1, 'first')");
$sql = 'SELECT title FROM posts WHERE id = ?';
$native = static function () use ($pdo, $sql): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(1, 1, PDO::PARAM_INT);
    $stmt->execute();
    /** @var list<mixed> $row */
    $row = $stmt->fetch(PDO::FETCH_NUM);
    $stmt->closeCursor();
    return $row[0];
};
$wrapped = static fn(): mixed => $db->fetchValue($sql, [1]);
$cases = ['PDO' => $native, 'kaly-db' => $wrapped];
$iterations = 10_000;
foreach ($cases as $call) {
    if ($call() !== 'first') {
        throw new RuntimeException('Invalid benchmark result');
    }
    for ($i = 0; $i < 1000; ++$i) {
        $call();
    }
}
printf("PHP %s; %s; SQLite in-memory; %d calls/sample\n", PHP_VERSION, PHP_OS_FAMILY, $iterations);
foreach ($cases as $name => $call) {
    $samples = [];
    for ($sample = 0; $sample < 5; ++$sample) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $call();
        }
        $samples[] = ((hrtime(true) - $start) / $iterations) / 1000;
    }
    sort($samples);
    printf("%-10s median %.3f µs/call (min %.3f, max %.3f)\n", $name, $samples[2], $samples[0], $samples[4]);
}
