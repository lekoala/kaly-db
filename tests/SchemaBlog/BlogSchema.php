<?php

declare(strict_types=1);

namespace Kaly\Db\Tests\SchemaBlog;

use Kaly\Db\Schema\AssembledSchema;
use Kaly\Db\Schema\CatalogLoader;
use Kaly\Db\Schema\SqlAssembler;

use function dirname;

final class BlogSchema
{
    public static function sqlite(): AssembledSchema
    {
        return self::assemble('sqlite');
    }

    public static function postgres(): AssembledSchema
    {
        return self::assemble('pgsql');
    }

    public static function path(string $driver): string
    {
        return dirname(__DIR__, 2) . '/examples/blog-schema/' . $driver;
    }

    private static function assemble(string $driver): AssembledSchema
    {
        return SqlAssembler::assemble(CatalogLoader::load(self::path($driver) . '/catalog.json'));
    }
}
