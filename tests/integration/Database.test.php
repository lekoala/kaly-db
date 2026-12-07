<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Parameter;
use Kaly\Db\Sql;
use Kaly\Db\Tests\DatabaseFixture;

use function Kaly\Tests\expect;
use function Kaly\Tests\skipIf;
use function Kaly\Tests\test;

$tests = [
    test('CRUD, NULL, bool, limit, expression, clock', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        expect($table->count())->toBe(2);
        expect($table->count(['active' => true]))->toBe(1);
        expect($table->count(['published_at' => null]))->toBe(2);
        expect($table->fetchOneBy(['id' => 2])['title'] ?? null)->toBe("O'Reilly");
        expect($table->fetchBy(orderBy: ['id' => 'DESC'], limit: 1, offset: 1)[0]['title'])->toBe('first');
        expect($table->exists(['id' => 1]))->toBe(true);
        expect($table->exists(['id' => 3]))->toBe(false);
        $time = new DateTimeImmutable('2026-01-02T03:04:05Z');
        expect($table->update(['views' => Sql::expr('views + ?', [2]), 'published_at' => $time], ['id' => 1, 'published_at' => null]))
            ->toBe(1);
        expect($table->update(['published_at' => $time], ['id' => 1, 'published_at' => null]))->toBe(0);
        expect($table->fetchOneBy(['id' => 1])['published_at'] ?? null)->toBe('2026-01-02 03:04:05.000000+00:00');
        expect((int) ($table->fetchOneBy(['id' => 1])['views'] ?? null))->toBe(2);
        expect($table->delete(['id' => 1]))->toBe(1);
        expect($table->fetchOneBy(['id' => 1]))->toBe(null);
    }),
    test('native fetch, mapping and pairs', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $tableName = $fixture->tableName;
        expect($db->fetchValue("SELECT title FROM $tableName WHERE id = :id", ['id' => 1]))->toBe('first');
        expect($db->fetchValue("SELECT published_at FROM $tableName WHERE id = ?", [1]))->toBe(null);
        expect(static fn() => $db->fetchValue("SELECT id FROM $tableName WHERE id = 999"))->toThrow(UnderflowException::class);
        expect($db->fetchColumn("SELECT title FROM $tableName ORDER BY id"))->toBe(['first', "O'Reilly"]);
        expect($db->fetchPairs("SELECT id, title FROM $tableName ORDER BY id"))->toBe([1 => 'first', 2 => "O'Reilly"]);
        expect($db->fetchAll("SELECT title FROM $tableName ORDER BY id", map: static fn(array $r): string => (string) $r['title']))->toBe([
            'first',
            "O'Reilly",
        ]);
        expect(iterator_to_array($db->iterate(
            "SELECT title FROM $tableName ORDER BY id",
            map: static fn(array $r): string => (string) $r['title'],
        )))->toBe(['first', "O'Reilly"]);
        expect(static fn() => $db->fetchPairs("SELECT 1, title FROM $tableName"))->toThrow(UnexpectedValueException::class);
    }),
    test('JSON parameter round-trips as text', static function (DatabaseFixture $fixture): void {
        $table = $fixture->table;
        $payload = ['name' => "O'Reilly", 'ratio' => 0.0];
        expect($table->update(['title' => Parameter::json($payload)], ['id' => 1]))->toBe(1);
        expect($table->fetchOneBy(['id' => 1])['title'] ?? null)->toBe('{"name":"O\'Reilly","ratio":0.0}');
    }),
    test('transaction rollback, commit, nested refusal', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $table = $fixture->table;
        expect(static fn() => $db->transactional(static function (Database $tx) use ($table): never {
            $table->delete(['id' => 1]);
            throw new DomainException('rollback');
        }))
            ->toThrow(DomainException::class);
        expect($table->count())->toBe(2);
        expect($db->transactional(static function (Database $tx) use ($table): int {
            expect(static fn() => $tx->transactional(static fn() => null))->toThrow(LogicException::class);
            return $table->delete(['id' => 1]);
        }))
            ->toBe(1);
        expect($table->count())->toBe(1);
        expect(static fn() => $db->transactional(static function () use ($table): void {
            $table->insert(['id' => 3, 'title' => 'new', 'active' => true, 'views' => 0]);
            $table->insert(['id' => 3, 'title' => 'duplicate', 'active' => true, 'views' => 0]);
        }))
            ->toThrow(PDOException::class);
        expect($table->count())->toBe(1);
    }),
    test('iterate fails on call and transaction refuses an unconsumed iterator', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $table = $fixture->table;
        $tableName = $fixture->tableName;
        expect(static fn() => $db->iterate("SELECT missing_column FROM $tableName"))->toThrow(PDOException::class);
        expect(static fn() => $db->transactional(static function (Database $tx) use ($table, $tableName): Generator {
            $table->delete(['id' => 1]);
            return $tx->iterate("SELECT id FROM $tableName");
        }))
            ->toThrow(LogicException::class);
        expect($table->count())->toBe(2);
    }),
    test('lastInsertId returns the driver string', static function (DatabaseFixture $fixture): void {
        $db = $fixture->db;
        $driver = $fixture->driver;
        $ids = 'kaly_db_ids_' . bin2hex(random_bytes(6));
        $column = match ($driver) {
            'pgsql' => 'id SERIAL PRIMARY KEY',
            'mysql' => 'id INTEGER AUTO_INCREMENT PRIMARY KEY',
            default => 'id INTEGER PRIMARY KEY',
        };
        $db->execute("CREATE TEMPORARY TABLE $ids ($column, label VARCHAR(20) NOT NULL)");
        $db->table($ids)->insert(['label' => 'a']);
        $db->table($ids)->insert(['label' => 'b']);
        $sequence = $driver === 'pgsql' ? (string) $db->fetchValue("SELECT pg_get_serial_sequence(?, 'id')", [$ids]) : null;
        expect($db->lastInsertId($sequence))->toBe('2');
    }),
];

$driver = DatabaseFixture::driverFromDsn();
return skipIf(
    getenv('KALY_DB_REQUIRE_DRIVER') !== '1' && !in_array($driver, PDO::getAvailableDrivers(), true),
    "Missing PDO driver $driver",
    $tests,
);
