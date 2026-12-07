<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Tests\Contract\ConnectionContractTest;

final class DbalExternalConnectionContractTest extends ConnectionContractTest
{
    private ?string $dsn = null;

    private string $driverName = '';

    protected function setUp(): void
    {
        $dsn = ExternalDsnTestSupport::resolveDsn();
        if ($dsn === null) {
            self::markTestSkipped(sprintf('%s is not set.', ExternalDsnTestSupport::ENV_VAR));
        }

        $driverName = ExternalDsnTestSupport::expectedDriverName($dsn);
        ExternalDsnTestSupport::assertRequiredExtensionLoaded($driverName);
        ExternalDsnTestSupport::resetDatabase($dsn);

        $this->dsn = $dsn;
        $this->driverName = $driverName;

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->inTransaction()) {
                $this->connection->rollback();
            }
        }

        if ($this->dsn !== null) {
            ExternalDsnTestSupport::resetDatabase($this->dsn);
        }

        parent::tearDown();
    }

    protected function createConnection(): ConnectionInterface
    {
        assert($this->dsn !== null);

        return DbalConnection::fromDsn($this->dsn);
    }

    protected function expectedDriverName(): string
    {
        return $this->driverName;
    }
}
