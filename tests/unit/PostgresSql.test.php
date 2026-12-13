<?php

declare(strict_types=1);

use Kaly\Db\Internal\CrudSql;
use Kaly\Db\Internal\Identifier;
use Kaly\Db\Parameter;
use Kaly\Db\Postgres\PostgresSql;
use Kaly\Db\Sql;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

function postgresConflictSql(): PostgresSql
{
    return new PostgresSql(new CrudSql(new Identifier('pgsql')));
}

return [
    test('insert-if-not-exists compiles a targeted do-nothing conflict', static function (): void {
        $q = postgresConflictSql()->insertIfNotExists('public.post_tags', ['post_id' => 7, 'tag_id' => 3]);
        expect($q->sql)
            ->toBe('INSERT INTO "public"."post_tags" ("post_id", "tag_id") VALUES (?, ?) ON CONFLICT ("post_id", "tag_id") DO NOTHING');
        expect($q->params)->toBe([7, 3]);
    }),
    test('get-or-create compiles PostgreSQL insert-or-select with a distinct key and values', static function (): void {
        $q = postgresConflictSql()->getOrCreate(
            'public.tags',
            ['tenant_id' => 7, 'name' => 'php'],
            ['created_at' => Sql::expr('CURRENT_TIMESTAMP'), 'label' => 'PHP'],
        );
        expect($q->sql)
            ->toBe(
                'INSERT INTO "public"."tags" ("tenant_id", "name", "created_at", "label") VALUES (?, ?, (CURRENT_TIMESTAMP'
                . "\n"
                . '), ?) '
                . 'ON CONFLICT ("tenant_id", "name") DO SELECT RETURNING *',
            );
        expect($q->params)->toBe([7, 'php', 'PHP']);
    }),
    test('upsert compiles explicit excluded assignments without touching other values', static function (): void {
        $q = postgresConflictSql()->upsert(
            'public.external_products',
            ['external_id' => 'x'],
            [
                'name' => 'Product',
                'price' => '10.00',
                'created_at' => 'initial',
                'updated_at' => Sql::expr('CURRENT_TIMESTAMP'),
            ],
            ['name', 'price', 'updated_at'],
        );
        expect($q->sql)
            ->toBe(
                'INSERT INTO "public"."external_products" ("external_id", "name", "price", "created_at", "updated_at") '
                . 'VALUES (?, ?, ?, ?, (CURRENT_TIMESTAMP'
                . "\n"
                . ')) ON CONFLICT ("external_id") DO UPDATE SET '
                . '"name" = EXCLUDED."name", "price" = EXCLUDED."price", "updated_at" = EXCLUDED."updated_at"',
            );
        expect($q->params)->toBe(['x', 'Product', '10.00', 'initial']);
    }),
    test('conflict operations reject invalid keys and overwrite attempts', static function (): void {
        $sql = postgresConflictSql();
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->insertIfNotExists('tags', []))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->insertIfNotExists('tags', ['name' => null]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->insertIfNotExists('tags', ['name' => Parameter::null()]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->insertIfNotExists('tags', ['name' => Sql::expr('lower(?)', ['php'])]))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->insertIfNotExists('tags', ['name' => 'php'], ['name' => 'overwritten']))
            ->toThrow(InvalidArgumentException::class);
    }),
    test('upsert requires explicit valid update columns', static function (): void {
        $sql = postgresConflictSql();
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->upsert('tags', ['name' => 'php'], ['label' => 'PHP'], []))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->upsert('tags', ['name' => 'php'], ['label' => 'PHP'], ['name']))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->upsert('tags', ['name' => 'php'], ['label' => 'PHP'], ['missing']))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->upsert('tags', ['name' => 'php'], ['label' => 'PHP'], ['label', 'label']))
            ->toThrow(InvalidArgumentException::class);
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->upsert('tags', ['name' => 'php'], ['label' => 'PHP'], ['label' => 'label']))
            ->toThrow(InvalidArgumentException::class);
    }),
];
