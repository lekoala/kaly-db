<?php

declare(strict_types=1);

namespace Kaly\Db;

use InvalidArgumentException;

/** Trusted developer-authored SQL with positional parameters, not user input. */
final readonly class SqlFragment
{
    /**
     * @param list<mixed> $params
     */
    public function __construct(
        public string $sql,
        public array $params = [],
    ) {
        if (trim($sql) === '') {
            throw new InvalidArgumentException('A SQL fragment requires non-empty SQL');
        }
        // Runtime guard: PHP does not enforce the docblock type.
        // @mago-expect analysis:redundant-condition-given-docblock-type,docblock-type-contradiction
        if (!array_is_list($params)) {
            throw new InvalidArgumentException('A SQL fragment requires positional parameters');
        }
    }
}
