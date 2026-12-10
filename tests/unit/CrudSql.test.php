<?php

declare(strict_types=1);

use Kaly\Db\Internal\CrudSql;
use Kaly\Db\Internal\Identifier;
use Kaly\Db\Internal\NonNullKeyParameter;
use Kaly\Db\Parameter;
use Kaly\Db\Sql;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('identifiers are quoted per driver, never sanitized', static function (): void {
        expect(new Identifier('pgsql')->table('public.posts'))->toBe('"public"."posts"');
        expect(new Identifier('mysql')->table('database.select'))->toBe('`database`.`select`');
        expect(new Identifier('sqlite')->column('select'))->toBe('"select"');
        foreach (['x;DROP', 'x..y', 'x y', 'x"', 'a.b.c', ''] as $name) {
            expect(static fn() => new Identifier('pgsql')->table($name))->toThrow(InvalidArgumentException::class);
        }
        expect(static fn() => new Identifier('other'))->toThrow(LogicException::class);
    }),
    test('select compiles equality, null, sort and pagination', static function (): void {
        $sql = new CrudSql(new Identifier('pgsql'));
        $q = $sql->select('public.posts', ['author_id' => 7, 'published_at' => null], ['id' => 'desc'], 10, 2);
        expect($q->sql)
            ->toBe('SELECT * FROM "public"."posts" WHERE "author_id" = ? AND "published_at" IS NULL ORDER BY "id" DESC LIMIT ? OFFSET ?');
        expect($q->params)->toBe([7, 10, 2]);
        expect(static fn() => $sql->select('posts', [], ['id' => 'DESC; DROP'], 1, 0))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->select('posts', [], [], null, 2))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->select('posts', [], [], -1, 0))->toThrow(InvalidArgumentException::class);
    }),
    test('empty read criteria omit the where clause', static function (): void {
        $sql = new CrudSql(new Identifier('sqlite'));
        expect($sql->select('posts', [], [], null, 0)->sql)->toBe('SELECT * FROM "posts"');
        expect($sql->select('posts', [], ['id' => 'ASC'], 10, 0)->sql)->toBe('SELECT * FROM "posts" ORDER BY "id" ASC LIMIT ?');
        expect($sql->count('posts', [])->sql)->toBe('SELECT COUNT(*) FROM "posts"');
        expect($sql->exists('posts', [])->sql)->toBe('SELECT 1 FROM "posts" LIMIT 1');
    }),
    test('mutations reject empty criteria and preserve expression parameter order', static function (): void {
        $sql = new CrudSql(new Identifier('sqlite'));
        $q = $sql->update('posts', ['views' => Sql::expr('views + ?', [2]), 'title' => 'new'], ['id' => 1, 'published_at' => null]);
        expect($q->sql)->toBe('UPDATE "posts" SET "views" = (views + ?), "title" = ? WHERE "id" = ? AND "published_at" IS NULL');
        expect($q->params)->toBe([2, 'new', 1]);
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->update('posts', ['id' => 1], []))->toThrow(InvalidArgumentException::class);
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->update('posts', [], ['id' => 1]))->toThrow(InvalidArgumentException::class);
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->delete('posts', []))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->delete('posts', ['id' => Sql::expr('1 OR 1 = 1')]))->toThrow(InvalidArgumentException::class);
        // @mago-expect analysis:invalid-argument
        expect(static fn() => Sql::expr('x', ['named' => 1]))->toThrow(InvalidArgumentException::class);
    }),
    test('get-or-create compiles PostgreSQL insert-or-select with a distinct key and values', static function (): void {
        $sql = new CrudSql(new Identifier('pgsql'));
        $q = $sql->getOrCreate(
            'public.tags',
            ['tenant_id' => 7, 'name' => 'php'],
            ['created_at' => Sql::expr('CURRENT_TIMESTAMP'), 'label' => 'PHP'],
        );
        expect($q->sql)
            ->toBe(
                'INSERT INTO "public"."tags" ("tenant_id", "name", "created_at", "label") VALUES (?, ?, (CURRENT_TIMESTAMP), ?) '
                . 'ON CONFLICT ("tenant_id", "name") DO SELECT RETURNING *',
            );
        expect(count($q->params))->toBe(3);
        $tenantParam = $q->params[0];
        $nameParam = $q->params[1];
        if (!$tenantParam instanceof NonNullKeyParameter || !$nameParam instanceof NonNullKeyParameter) {
            throw new RuntimeException('Get-or-create key parameters were not marked');
        }
        expect($tenantParam->value)->toBe(7);
        expect($nameParam->value)->toBe('php');
        expect($q->params[2])->toBe('PHP');

        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->getOrCreate('tags', []))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->getOrCreate('tags', ['name' => null]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->getOrCreate('tags', ['name' => Parameter::null()]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->getOrCreate('tags', ['name' => Sql::expr('lower(?)', ['php'])]))
            ->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->getOrCreate('tags', ['name' => 'php'], ['name' => 'overwritten']))
            ->toThrow(InvalidArgumentException::class);
    }),
    test('truncate uses native whole-table SQL', static function (): void {
        expect(new CrudSql(new Identifier('sqlite'))->truncate('public.posts')->sql)->toBe('DELETE FROM "public"."posts"');
        expect(new CrudSql(new Identifier('pgsql'))->truncate('public.posts')->sql)->toBe('TRUNCATE TABLE "public"."posts"');
        expect(new CrudSql(new Identifier('mysql'))->truncate('posts')->sql)->toBe('TRUNCATE TABLE `posts`');
    }),
    test('batch insert accepts different key order but not different columns', static function (): void {
        $sql = new CrudSql(new Identifier('mysql'));
        $q = $sql->insert('posts', [['id' => 1, 'title' => 'a'], ['title' => 'b', 'id' => 2]]);
        expect($q->sql)->toBe('INSERT INTO `posts` (`id`, `title`) VALUES (?, ?), (?, ?)');
        expect($q->params)->toBe([1, 'a', 2, 'b']);
        expect(static fn() => $sql->insert('posts', [['id' => 1], ['title' => 'x']]))->toThrow(InvalidArgumentException::class);
        expect(static fn() => $sql->insert('posts', [[]]))->toThrow(InvalidArgumentException::class);
        // @mago-expect analysis:invalid-argument
        expect(static fn() => $sql->insert('posts', ['not-array']))->toThrow(InvalidArgumentException::class);
    }),
];
