<?php

declare(strict_types=1);

use Kaly\Db\Internal\CrudSql;
use Kaly\Db\Internal\Identifier;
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
    test('SQL fragments become reusable read predicates', static function (): void {
        $sql = new CrudSql(new Identifier('pgsql'));
        $where = Sql::expr('tenant = ? AND (name LIKE ? OR email LIKE ?)', [7, 'a%', 'a%']);
        $q = $sql->select('public.posts', $where, ['id' => 'desc'], 10, 2);
        expect($q->sql)
            ->toBe(
                'SELECT * FROM "public"."posts" WHERE (tenant = ? AND (name LIKE ? OR email LIKE ?)'
                . "\n"
                . ') ORDER BY "id" DESC LIMIT ? OFFSET ?',
            );
        expect($q->params)->toBe([7, 'a%', 'a%', 10, 2]);
        expect($sql->count('posts', $where)->sql)
            ->toBe('SELECT COUNT(*) FROM "posts" WHERE (tenant = ? AND (name LIKE ? OR email LIKE ?)' . "\n" . ')');
        expect($sql->exists('posts', $where)->sql)
            ->toBe('SELECT 1 FROM "posts" WHERE (tenant = ? AND (name LIKE ? OR email LIKE ?)' . "\n" . ') LIMIT 1');
        expect(static fn() => $sql->count('posts', Sql::expr('WHERE id = 1')))->toThrow(InvalidArgumentException::class);
        $commented = Sql::expr('tenant = ? -- tenant scope', [7]);
        expect($sql->count('posts', $commented)->sql)->toBe("SELECT COUNT(*) FROM \"posts\" WHERE (tenant = ? -- tenant scope\n)");
    }),
    test('Sql and/or compose grouping and positional parameter order', static function (): void {
        $where = Sql::and(Sql::expr('tenant = ?', [7]), Sql::or(Sql::expr('name LIKE ?', ['a%']), Sql::expr('email LIKE ?', ['a%'])));
        expect($where->sql)->toBe("(tenant = ?\n) AND ((name LIKE ?\n) OR (email LIKE ?\n)\n)");
        expect($where->params)->toBe([7, 'a%', 'a%']);
        $parameterless = Sql::and(Sql::expr('published_at IS NULL'));
        expect($parameterless->sql)->toBe("(published_at IS NULL\n)");
        expect($parameterless->params)->toBe([]);
        $commented = Sql::and(Sql::expr('tenant = ? -- tenant scope', [7]), Sql::expr('active = ?', [true]));
        expect($commented->sql)->toBe("(tenant = ? -- tenant scope\n) AND (active = ?\n)");
        expect($commented->params)->toBe([7, true]);
        expect(Sql::and(...))->toThrow(InvalidArgumentException::class);
        expect(Sql::or(...))->toThrow(InvalidArgumentException::class);
    }),
    test('mutations reject empty criteria and preserve expression parameter order', static function (): void {
        $sql = new CrudSql(new Identifier('sqlite'));
        $q = $sql->update('posts', ['views' => Sql::expr('views + ?', [2]), 'title' => 'new'], ['id' => 1, 'published_at' => null]);
        expect($q->sql)
            ->toBe('UPDATE "posts" SET "views" = (views + ?' . "\n" . '), "title" = ? WHERE "id" = ? AND "published_at" IS NULL');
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
