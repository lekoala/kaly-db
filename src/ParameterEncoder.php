<?php

declare(strict_types=1);

namespace Kaly\Db;

/** Application/driver-specific object encoding; null means unsupported. */
interface ParameterEncoder
{
    public function encode(object $value): ?Parameter;
}
