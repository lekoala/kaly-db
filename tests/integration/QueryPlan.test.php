<?php

declare(strict_types=1);

use Kaly\Db\Tests\DatabaseFixture;

use function Kaly\Tests\expect;
use function Kaly\Tests\skip;
use function Kaly\Tests\skipIf;
use function Kaly\Tests\test;

$tests = [
    test('explain decodes a PostgreSQL JSON plan through the existing parameter binder', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql') {
            skip('PostgreSQL query plan inspection');
        }

        $table = $fixture->tableName;
        $plan = $fixture->db->postgres()->explain("SELECT id, title FROM $table WHERE id = ? AND title = ?", [1, 'first']);

        expect($plan->estimatedRows() >= 0.0)->toBe(true);
        expect($plan->totalCost() >= 0.0)->toBe(true);
        expect(count($plan->nodes()) > 0)->toBe(true);

        $manualSequentialScan = false;
        $indexNames = [];
        foreach ($plan->nodes() as $node) {
            if (($node['Node Type'] ?? null) === 'Seq Scan' && ($node['Relation Name'] ?? null) === $table) {
                $manualSequentialScan = true;
            }
            if (isset($node['Index Name']) && is_string($node['Index Name'])) {
                $indexNames[] = $node['Index Name'];
            }
        }

        expect($plan->hasSequentialScan($table))->toBe($manualSequentialScan);
        expect($plan->usesIndex('definitely_missing_index'))->toBe(false);
        foreach ($indexNames as $indexName) {
            expect($plan->usesIndex($indexName))->toBe(true);
        }
    }),

    test('explain does not depend on PDO column name casing', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql') {
            skip('PostgreSQL query plan inspection');
        }

        $pdo = $fixture->db->pdo();
        $case = (int) $pdo->getAttribute(PDO::ATTR_CASE);
        $pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_LOWER);
        try {
            $plan = $fixture->db->postgres()->explain('SELECT 1');
            expect(count($plan->nodes()) > 0)->toBe(true);
        } finally {
            $pdo->setAttribute(PDO::ATTR_CASE, $case);
        }
    }),

    test('explain does not execute the explained statement', static function (DatabaseFixture $fixture): void {
        if ($fixture->driver !== 'pgsql') {
            skip('PostgreSQL query plan inspection');
        }

        $table = $fixture->tableName;
        $countBefore = $fixture->table->count();
        $plan = $fixture->db->postgres()->explain(
            "INSERT INTO $table (id, title, active, views, published_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (id) DO NOTHING",
            [100, 'planned only', true, 0, null],
        );

        expect($plan->usesIndex($table . '_pkey'))->toBe(true);
        expect($fixture->table->count())->toBe($countBefore);
    }),
];

$driver = DatabaseFixture::driverFromDsn();
return skipIf(
    getenv('KALY_DB_REQUIRE_DRIVER') !== '1' && !in_array($driver, PDO::getAvailableDrivers(), true),
    "Missing PDO driver $driver",
    $tests,
);
