<?php

declare(strict_types=1);

use Kaly\Db\Tests\DatabaseFixture;
use Kaly\Tests\Resource\ResourceDefinitions;

return ResourceDefinitions::create()->factory(DatabaseFixture::class, DatabaseFixture::connect(...));
