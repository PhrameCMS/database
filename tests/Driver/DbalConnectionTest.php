<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DbalUniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Query;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\DbalQueryBuilder;
use PhrameCms\Database\Driver\DbalSchemaBuilder;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use RuntimeException;

final class DbalConnectionTest extends TestCase
{
    public function testFromDsnRejectsEmptyDsn(): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Database DSN cannot be empty.');

        DbalConnection::fromDsn('   ');
    }

    public function testFromDsnTranslatesDbalExceptionForUnknownScheme(): void
    {
        $this->expectException(DatabaseException::class);

        DbalConnection::fromDsn('unknown_driver://localhost/test');
    }

    public function testFromDsnParsesSupportedSchemesAndDriverOptions(): void
    {
        $sqlite = DbalConnection::fromDsn('sqlite::memory:', [\PDO::ATTR_TIMEOUT => 5]);
        $pgsql = DbalConnection::fromDsn('pgsql://user:secret@localhost:5432/phrame');
        $mysql = DbalConnection::fromDsn('mysql://user:secret@127.0.0.1:3306/phrame');
        $mariadb = DbalConnection::fromDsn('mariadb://user:secret@127.0.0.1:3306/phrame');

        self::assertInstanceOf(DbalQueryBuilder::class, $sqlite->query());
        self::assertInstanceOf(DbalSchemaBuilder::class, $sqlite->schema());
        self::assertInstanceOf(DbalQueryBuilder::class, $pgsql->query());
        self::assertInstanceOf(DbalQueryBuilder::class, $mysql->query());
        self::assertInstanceOf(DbalQueryBuilder::class, $mariadb->query());
    }

    public function testDriverNameMapsKnownAndFallbackPlatforms(): void
    {
        $cases = [
            [new SQLitePlatform(), 'sqlite'],
            [new PostgreSQLPlatform(), 'pgsql'],
            [new MySQL80Platform(), 'mysql'],
            [new SQLServerPlatform(), 'sqlserver'],
        ];

        foreach ($cases as [$platform, $expected]) {
            $dbal = self::createStub(Connection::class);
            $dbal->method('getDatabasePlatform')->willReturn($platform);

            self::assertSame($expected, DbalConnection::fromDbal($dbal)->driverName());
        }
    }

    public function testDriverNameTranslatesDbalException(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('getDatabasePlatform')->willThrowException(self::createDbalDriverException('platform failed'));

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('platform failed');

        DbalConnection::fromDbal($dbal)->driverName();
    }

    public function testSelectBindsInferredPositionalParameterTypes(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())
            ->method('fetchAllAssociative')
            ->with(
                'SELECT * FROM users WHERE a = ? AND b = ? AND c = ? AND d = ? AND e = ?',
                [null, true, 42, 'alice', 3.14],
                [
                    ParameterType::NULL,
                    ParameterType::BOOLEAN,
                    ParameterType::INTEGER,
                    ParameterType::STRING,
                    ParameterType::STRING,
                ],
            )
            ->willReturn([['id' => 1, 'name' => 'alice']]);

        $rows = DbalConnection::fromDbal($dbal)->select(
            'SELECT * FROM users WHERE a = ? AND b = ? AND c = ? AND d = ? AND e = ?',
            [null, true, 42, 'alice', 3.14],
        );

        self::assertSame([['id' => 1, 'name' => 'alice']], $rows);
    }

    public function testSelectBindsInferredNamedParameterTypes(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())
            ->method('fetchAllAssociative')
            ->with(
                'SELECT * FROM users WHERE active = :active AND id = :id',
                ['active' => false, 'id' => 7],
                ['active' => ParameterType::BOOLEAN, 'id' => ParameterType::INTEGER],
            )
            ->willReturn([]);

        self::assertSame(
            [],
            DbalConnection::fromDbal($dbal)->select(
                'SELECT * FROM users WHERE active = :active AND id = :id',
                ['active' => false, 'id' => 7],
            ),
        );
    }

    public function testSelectWithNoParamsPassesEmptyArrays(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())
            ->method('fetchAllAssociative')
            ->with('SELECT 1', [], [])
            ->willReturn([['1' => 1]]);

        self::assertSame([['1' => 1]], DbalConnection::fromDbal($dbal)->select('SELECT 1'));
    }

    public function testSelectRejectsMixedPositionalAndNamedParams(): void
    {
        $dbal = self::createStub(Connection::class);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('cannot mix positional and named');

        DbalConnection::fromDbal($dbal)->select('SELECT 1', [0 => 'a', 'name' => 'b']);
    }

    public function testSelectRejectsNonSequentialPositionalParams(): void
    {
        $dbal = self::createStub(Connection::class);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('sequential zero-based');

        DbalConnection::fromDbal($dbal)->select('SELECT 1', [1 => 'a']);
    }

    public function testSelectRejectsNonScalarParamValues(): void
    {
        $dbal = self::createStub(Connection::class);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsupported query parameter type "array"');

        DbalConnection::fromDbal($dbal)->select('SELECT 1', [['nested']]);
    }

    public function testSelectTranslatesDbalExceptionToQueryException(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('fetchAllAssociative')->willThrowException(self::createDbalDriverException('bad sql'));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('bad sql');

        DbalConnection::fromDbal($dbal)->select('SELECT * FROM missing');
    }

    public function testExecuteReturnsAffectedRowCountAndTranslatesExceptions(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())
            ->method('executeStatement')
            ->with('DELETE FROM users WHERE id = ?', [5], [ParameterType::INTEGER])
            ->willReturn('2');

        self::assertSame(2, DbalConnection::fromDbal($dbal)->execute('DELETE FROM users WHERE id = ?', [5]));
    }

    public function testExecuteTranslatesUniqueConstraintViolationException(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('executeStatement')->willThrowException(self::createDbalUniqueException('duplicate key'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('duplicate key');

        DbalConnection::fromDbal($dbal)->execute('INSERT INTO users (email) VALUES (?)', ['a@b.test']);
    }

    public function testExecuteTranslatesGenericDbalExceptionToQueryException(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('executeStatement')->willThrowException(self::createDbalDriverException('syntax error'));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('syntax error');

        DbalConnection::fromDbal($dbal)->execute('INVALID SQL');
    }

    public function testLastInsertIdReturnsStringAndSupportsPostgresSequence(): void
    {
        $sqliteDbal = self::createStub(Connection::class);
        $sqliteDbal->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $sqliteDbal->method('lastInsertId')->willReturn(42);

        self::assertSame('42', DbalConnection::fromDbal($sqliteDbal)->lastInsertId());
        self::assertSame('42', DbalConnection::fromDbal($sqliteDbal)->lastInsertId('ignored_on_sqlite'));

        $pgDbal = $this->createMock(Connection::class);
        $pgDbal->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $pgDbal->expects(self::once())
            ->method('fetchOne')
            ->with('SELECT CURRVAL(?)', ['users_id_seq'], [ParameterType::STRING])
            ->willReturn('99');

        self::assertSame('99', DbalConnection::fromDbal($pgDbal)->lastInsertId('users_id_seq'));
    }

    public function testLastInsertIdThrowsDatabaseExceptionWhenPostgresSequenceInvalidOrDbalFails(): void
    {
        $pgDbal = self::createStub(Connection::class);
        $pgDbal->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $pgDbal->method('fetchOne')->willReturn(false);

        try {
            DbalConnection::fromDbal($pgDbal)->lastInsertId('users_id_seq');
            self::fail('Expected DatabaseException for invalid sequence value.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('users_id_seq', $e->getMessage());
        }

        $failingDbal = self::createStub(Connection::class);
        $failingDbal->method('lastInsertId')->willThrowException(self::createDbalDriverException('no identity'));

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('no identity');

        DbalConnection::fromDbal($failingDbal)->lastInsertId();
    }

    public function testTransactionLifecycleAndExceptionTranslation(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())->method('beginTransaction');
        $dbal->expects(self::once())->method('commit');
        $dbal->expects(self::once())->method('rollBack');
        $dbal->expects(self::once())->method('isTransactionActive')->willReturn(true);

        $conn = DbalConnection::fromDbal($dbal);
        $conn->beginTransaction();
        self::assertTrue($conn->inTransaction());
        $conn->commit();
        $conn->rollback();
    }

    public function testTransactionMethodsTranslateDbalExceptions(): void
    {
        foreach (['beginTransaction', 'commit', 'rollback'] as $method) {
            $dbalMethod = $method === 'rollback' ? 'rollBack' : $method;
            $dbal = self::createStub(Connection::class);
            $dbal->method($dbalMethod)->willThrowException(self::createDbalDriverException($method . ' failed'));

            try {
                DbalConnection::fromDbal($dbal)->{$method}();
                self::fail('Expected TransactionException for ' . $method);
            } catch (TransactionException $e) {
                self::assertStringContainsString($method . ' failed', $e->getMessage());
            }
        }
    }

    public function testTransactionalCommitsAndPassesSelfToCallback(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())->method('beginTransaction');
        $dbal->expects(self::once())->method('commit');
        $dbal->expects(self::never())->method('rollBack');

        $conn = DbalConnection::fromDbal($dbal);
        $received = null;

        $result = $conn->transactional(static function (DbalConnection $inner) use (&$received): string {
            $received = $inner;

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame($conn, $received);
    }

    public function testTransactionalRollsBackAndRethrowsOriginalThrowable(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())->method('beginTransaction');
        $dbal->expects(self::never())->method('commit');
        $dbal->expects(self::once())->method('isTransactionActive')->willReturn(true);
        $dbal->expects(self::once())->method('rollBack');

        $conn = DbalConnection::fromDbal($dbal);
        $boom = new RuntimeException('domain failure');

        $caught = null;

        try {
            $conn->transactional(static function () use ($boom): void {
                throw $boom;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        self::assertSame($boom, $caught);
    }

    public function testTransactionalPreservesOriginalFailureWhenRollbackFails(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('isTransactionActive')->willReturn(true);
        $dbal->method('rollBack')->willThrowException(self::createDbalDriverException('rollback failed'));

        $conn = DbalConnection::fromDbal($dbal);
        $boom = new RuntimeException('primary failure');
        $caught = null;

        try {
            $conn->transactional(static function () use ($boom): void {
                throw $boom;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        self::assertSame($boom, $caught);
    }

    public function testTransactionalTranslatesLeakedDbalExceptions(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('isTransactionActive')->willReturn(false);

        $conn = DbalConnection::fromDbal($dbal);

        try {
            $conn->transactional(static function (): void {
                throw self::createDbalUniqueException('leaked unique');
            });
        } catch (UniqueConstraintViolationException $e) {
            self::assertStringContainsString('leaked unique', $e->getMessage());
        }

        try {
            $conn->transactional(static function (): void {
                throw self::createDbalDriverException('leaked generic');
            });
        } catch (DatabaseException $e) {
            self::assertStringContainsString('leaked generic', $e->getMessage());
        }
    }

    public function testNoPublicMethodExposesDoctrineReturnTypes(): void
    {
        $reflection = new ReflectionClass(DbalConnection::class);

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $returnType = $method->getReturnType();
            if ($returnType instanceof ReflectionNamedType) {
                self::assertStringNotContainsStringIgnoringCase('Doctrine\\', $returnType->getName());
            } elseif ($returnType instanceof ReflectionUnionType) {
                foreach ($returnType->getTypes() as $subType) {
                    if ($subType instanceof ReflectionNamedType) {
                        self::assertStringNotContainsStringIgnoringCase('Doctrine\\', $subType->getName());
                    }
                }
            }
        }
    }

    private static function createDbalDriverException(string $message): \Doctrine\DBAL\Exception\DriverException
    {
        $driverException = new class ($message) extends AbstractException {};

        return new \Doctrine\DBAL\Exception\DriverException($driverException, new Query('SELECT 1', [], []));
    }

    private static function createDbalUniqueException(string $message): DbalUniqueConstraintViolationException
    {
        $driverException = new class ($message) extends AbstractException {};

        return new DbalUniqueConstraintViolationException($driverException, new Query('INSERT', [], []));
    }
}
