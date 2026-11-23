<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Tests\Contract\ConnectionContractTest;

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
