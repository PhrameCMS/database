<?php

declare(strict_types=1);

namespace Phrame\Database\Tests\Driver;

use Phrame\Database\Contract\ConnectionInterface;
use Phrame\Database\Driver\DbalConnection;
use Phrame\Database\Tests\Contract\ConnectionContractTest;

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
