<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use PhrameCms\Database\Driver\DbalConnection;

final class DbalSqliteIntegrationTest extends DbalDriverIntegrationTestCase
{
    protected function createConnection(): DbalConnection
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
