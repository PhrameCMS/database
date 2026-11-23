<?php

declare(strict_types=1);

namespace Phrame\Database\Tests\Driver;

use Phrame\Database\Contract\ConnectionInterface;
use Phrame\Database\Driver\InMemoryConnection;
use Phrame\Database\Tests\Contract\ConnectionContractTest;

final class InMemoryConnectionContractTest extends ConnectionContractTest
{
    protected function createConnection(): ConnectionInterface
    {
        return new InMemoryConnection();
    }

    protected function expectedDriverName(): string
    {
        return 'memory';
    }
}
