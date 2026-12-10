<?php

declare(strict_types=1);

namespace Kaly\Db\Internal;

/** @internal Marks a get-or-create key parameter for validation after encoding. */
final readonly class NonNullKeyParameter
{
    public function __construct(
        public mixed $value,
    ) {}
}
