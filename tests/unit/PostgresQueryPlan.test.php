<?php

declare(strict_types=1);

use Kaly\Db\Database;
use Kaly\Db\Postgres\QueryPlan;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

function postgres_query_plan_fixture(): QueryPlan
{
    return new QueryPlan([
        [
            'Plan' => [
                'Node Type' => 'Limit',
                'Total Cost' => 20.5,
                'Plan Rows' => 20,
                'Plans' => [
                    [
                        'Node Type' => 'Nested Loop',
                        'Plans' => [
                            [
                                'Node Type' => 'Index Scan',
                                'Index Name' => 'idx_orders_customer_date',
                                'Relation Name' => 'orders',
                            ],
                            [
                                'Node Type' => 'Seq Scan',
                                'Relation Name' => 'customers',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);
}

return [
    test('query plan exposes raw nodes and targeted structural facts', static function (): void {
        $plan = postgres_query_plan_fixture();

        $raw = $plan->raw();
        expect($raw[0]['Plan']['Node Type'] ?? null)->toBe('Limit');
        expect($plan->estimatedRows())->toBe(20.0);
        expect($plan->totalCost())->toBe(20.5);
        expect($plan->usesIndex('idx_orders_customer_date'))->toBe(true);
        expect($plan->usesIndex('missing_index'))->toBe(false);

        $conflictPlan = new QueryPlan([
            [
                'Plan' => [
                    'Node Type' => 'ModifyTable',
                    'Conflict Arbiter Indexes' => ['orders_pkey'],
                ],
            ],
        ]);
        expect($conflictPlan->usesIndex('orders_pkey'))->toBe(true);
        expect($plan->hasSequentialScan('customers'))->toBe(true);
        expect($plan->hasSequentialScan('orders'))->toBe(false);

        $nodes = $plan->nodes();
        expect(count($nodes))->toBe(4);
        expect($nodes[0]['Node Type'] ?? null)->toBe('Limit');
        expect($nodes[1]['Node Type'] ?? null)->toBe('Nested Loop');
        expect($nodes[2]['Node Type'] ?? null)->toBe('Index Scan');
        expect($nodes[3]['Node Type'] ?? null)->toBe('Seq Scan');
    }),

    test('query plan rejects malformed decoded output and empty inspection names', static function (): void {
        expect(static fn() => new QueryPlan([]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => new QueryPlan([['Plan' => null]]))->toThrow(InvalidArgumentException::class);

        $plan = postgres_query_plan_fixture();
        expect(static fn() => $plan->usesIndex(''))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $plan->hasSequentialScan(''))->toThrow(InvalidArgumentException::class);
    }),

    test('explain requires a PostgreSQL connection and a non-empty statement', static function (): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db = new Database($pdo);

        expect(static fn() => $db->postgres()->explain('SELECT 1'))
            ->toThrow(LogicException::class, 'explain requires a PostgreSQL connection');
        expect(static fn() => $db->postgres()->explain('  '))
            ->toThrow(InvalidArgumentException::class, 'Cannot explain an empty SQL statement');
    }),
];
