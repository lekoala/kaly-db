<?php

declare(strict_types=1);

namespace Kaly\Db\Schema;

/**
 * @internal A resolved SQL file, keyed by its canonical relative path.
 */
final readonly class SqlSource
{
    public function __construct(
        public string $path,
        public string $sql,
        public string $sha256,
    ) {}
}
