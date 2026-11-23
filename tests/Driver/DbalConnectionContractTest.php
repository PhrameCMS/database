<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Tests\Contract\ConnectionContractTest;

final class DbalConnectionContractTest extends ConnectionContractTest
{
    protected function createConnection(): ConnectionInterface
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        return DbalConnection::fromDsn('sqlite::memory:');
    }

    protected function expectedDriverName(): string
    {
        return 'sqlite';
    }
}
