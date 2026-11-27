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
use PhrameCms\Database\Contract\ConnectionInterface;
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

    public function testAfterCommitExecutesImmediatelyOutsideTransactionAndDoesNotQueue(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->expects(self::once())->method('isTransactionActive')->willReturn(false);
        $dbal->expects(self::once())->method('beginTransaction');
        $dbal->expects(self::once())->method('commit');

        $conn = DbalConnection::fromDbal($dbal);
        $state = new FakeDbalTransactionState();

        $conn->afterCommit(static function () use ($state): void {
            $state->record('immediate');
        });
        $state->record('before-next-tx');

        $conn->beginTransaction();
        $conn->commit();
        $state->record('after-next-tx');

        self::assertSame(['immediate', 'before-next-tx', 'after-next-tx'], $state->events());
    }

    public function testAfterCommitDefersFifoUntilCommitAndDiscardsOnRollback(): void
    {
        [$dbal, $state] = $this->createStatefulDbalStub();
        $conn = DbalConnection::fromDbal($dbal);

        // Begin + two afterCommit callbacks + commit -> runs after dbal:commit in FIFO order
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('cb:1');
        });
        $conn->afterCommit(static function () use ($state): void {
            $state->record('cb:2');
        });
        $conn->commit();

        self::assertSame(['dbal:begin:1', 'dbal:commit:1', 'cb:1', 'cb:2'], $state->events());

        // Begin + afterCommit + rollback -> discarded
        $state->clearEvents();
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('cb:rolled-back');
        });
        $conn->rollback();

        $conn->beginTransaction();
        $conn->commit();

        self::assertSame(['dbal:begin:1', 'dbal:rollback:1', 'dbal:begin:1', 'dbal:commit:1'], $state->events());
    }

    public function testAfterCommitHandlesNestedTransactionsAndSavepoints(): void
    {
        [$dbal, $state] = $this->createStatefulDbalStub();
        $conn = DbalConnection::fromDbal($dbal);

        // 1. Outer + inner commit -> all run at outer commit in FIFO order
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('outer-before');
        });
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('inner');
        });
        $conn->commit();
        self::assertSame(['dbal:begin:1', 'dbal:begin:2', 'dbal:commit:2'], $state->events());

        $conn->afterCommit(static function () use ($state): void {
            $state->record('outer-after');
        });
        $conn->commit();
        self::assertSame(
            ['dbal:begin:1', 'dbal:begin:2', 'dbal:commit:2', 'dbal:commit:1', 'outer-before', 'inner', 'outer-after'],
            $state->events(),
        );

        // 2. Inner commit + outer rollback -> all discarded
        $state->clearEvents();
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('outer');
        });
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('inner');
        });
        $conn->commit();
        $conn->rollback();
        self::assertSame(['dbal:begin:1', 'dbal:begin:2', 'dbal:commit:2', 'dbal:rollback:1'], $state->events());

        // 3. Inner rollback + outer commit -> inner discarded, outer runs FIFO
        $state->clearEvents();
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('outer-before');
        });
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('inner-discarded');
        });
        $conn->rollback();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('outer-after');
        });
        $conn->commit();
        self::assertSame(
            ['dbal:begin:1', 'dbal:begin:2', 'dbal:rollback:2', 'dbal:commit:1', 'outer-before', 'outer-after'],
            $state->events(),
        );
    }

    public function testAfterCommitSyncsPreExistingDbalTransactionsIncludingNestedSavepoints(): void
    {
        // Case A: Pre-existing level-1 transaction on minimal stub (getTransactionNestingLevel defaults to 0 -> max(1, 0) = 1)
        $minimalDbal = self::createStub(Connection::class);
        $minimalDbal->method('isTransactionActive')->willReturn(true);
        $minimalConn = DbalConnection::fromDbal($minimalDbal);

        $calls = 0;
        $minimalConn->afterCommit(static function () use (&$calls): void {
            $calls++;
        });
        self::assertSame(0, $calls);
        $minimalConn->commit();
        self::assertSame(1, $calls);

        // Case B: Pre-existing level-2 nested transaction before first afterCommit()
        [$nestedDbal, $nestedState] = $this->createStatefulDbalStub(2);
        $nestedConn = DbalConnection::fromDbal($nestedDbal);
        $nestedConn->afterCommit(static function () use ($nestedState): void {
            $nestedState->record('from-savepoint');
        });

        // Inner savepoint commit must NOT fire yet
        $nestedConn->commit();
        self::assertSame(['dbal:commit:2'], $nestedState->events());

        // Outermost commit fires promoted callback
        $nestedConn->commit();
        self::assertSame(['dbal:commit:2', 'dbal:commit:1', 'from-savepoint'], $nestedState->events());

        // Case C: Pre-existing level-1 transaction followed by beginTransaction() on wrapper
        [$dbal2, $state2] = $this->createStatefulDbalStub(1);
        $conn2 = DbalConnection::fromDbal($dbal2);
        $conn2->beginTransaction();
        $conn2->afterCommit(static function () use ($state2): void {
            $state2->record('nested-after-preexisting');
        });
        $conn2->commit();
        self::assertSame(['dbal:begin:2', 'dbal:commit:2'], $state2->events());
        $conn2->commit();
        self::assertSame(['dbal:begin:2', 'dbal:commit:2', 'dbal:commit:1', 'nested-after-preexisting'], $state2->events());
    }

    public function testAfterCommitTrimsScopesWhenCommitOrRollbackThrowsDbalException(): void
    {
        // 1. Commit failure dropping nesting level 1 -> 0 discards callback
        [$dbal, $state] = $this->createStatefulDbalStub();
        $state->failCommitTimes = 1;

        $conn = DbalConnection::fromDbal($dbal);
        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($state): void {
            $state->record('never-runs');
        });

        try {
            $conn->commit();
            self::fail('Expected TransactionException.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }

        $conn->beginTransaction();
        $conn->commit();
        self::assertSame(['dbal:begin:1', 'dbal:commit:1', 'dbal:begin:1', 'dbal:commit:1'], $state->events());

        // 2. Nested commit failure dropping level 2 -> 1 discards only inner scope, preserves outer scope
        [$dbal2, $state2] = $this->createStatefulDbalStub();
        $state2->failCommitTimes = 1;

        $conn2 = DbalConnection::fromDbal($dbal2);
        $conn2->beginTransaction();
        $conn2->afterCommit(static function () use ($state2): void {
            $state2->record('outer-preserved');
        });
        $conn2->beginTransaction();
        $conn2->afterCommit(static function () use ($state2): void {
            $state2->record('inner-failed');
        });

        try {
            $conn2->commit();
            self::fail('Expected TransactionException.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }

        $conn2->commit();
        self::assertSame(
            ['dbal:begin:1', 'dbal:begin:2', 'dbal:commit:2', 'dbal:commit:1', 'outer-preserved'],
            $state2->events(),
        );

        // 3. Commit failure keeping nesting level 1 (rollback-only) preserves scope until rollback() discards it
        [$dbal3, $state3] = $this->createStatefulDbalStub();
        $state3->failCommitTimes = 1;
        $state3->commitFailLeavesNestingIntact = true;

        $conn3 = DbalConnection::fromDbal($dbal3);
        $conn3->beginTransaction();
        $conn3->afterCommit(static function () use ($state3): void {
            $state3->record('rollback-only-discarded');
        });

        try {
            $conn3->commit();
            self::fail('Expected TransactionException.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }

        $conn3->rollback();
        self::assertSame(['dbal:begin:1', 'dbal:commit:1', 'dbal:rollback:1'], $state3->events());

        // 4. Rollback failure dropping nesting level 1 -> 0 discards scope
        [$dbal4, $state4] = $this->createStatefulDbalStub();
        $state4->failRollbackTimes = 1;

        $conn4 = DbalConnection::fromDbal($dbal4);
        $conn4->beginTransaction();
        $conn4->afterCommit(static function () use ($state4): void {
            $state4->record('rollback-failed-discarded');
        });

        try {
            $conn4->rollback();
            self::fail('Expected TransactionException.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }

        $conn4->beginTransaction();
        $conn4->commit();
        self::assertSame(['dbal:begin:1', 'dbal:rollback:1', 'dbal:begin:1', 'dbal:commit:1'], $state4->events());
    }

    public function testAfterCommitReentrancyAndExceptionSafetyDrainsQueue(): void
    {
        [$dbal, $state] = $this->createStatefulDbalStub();
        $conn = DbalConnection::fromDbal($dbal);

        // Throwing callback drains queue and does not trigger rollback
        $caught = null;

        try {
            $conn->transactional(static function (ConnectionInterface $c) use ($state): void {
                $c->afterCommit(static function () use ($state): void {
                    $state->record('cb:throws');

                    throw new RuntimeException('post-commit error');
                });
                $c->afterCommit(static function () use ($state): void {
                    $state->record('cb:skipped');
                });
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(RuntimeException::class, $caught);
        self::assertSame('post-commit error', $caught->getMessage());
        self::assertSame(['dbal:begin:1', 'dbal:commit:1', 'cb:throws'], $state->events());
        self::assertSame(0, $state->rollbackCalls);

        // Subsequent transaction does not re-fire stale callbacks; re-entrant afterCommit runs immediately
        $state->clearEvents();
        $conn->transactional(static function (ConnectionInterface $c) use ($state): void {
            $c->afterCommit(static function () use ($c, $state): void {
                $state->record('outer');
                $c->afterCommit(static function () use ($state): void {
                    $state->record('immediate');
                });
            });
        });

        self::assertSame(['dbal:begin:1', 'dbal:commit:1', 'outer', 'immediate'], $state->events());
    }

    /**
     * @return array{Connection, FakeDbalTransactionState}
     */
    private function createStatefulDbalStub(int $initialNesting = 0): array
    {
        $state = new FakeDbalTransactionState($initialNesting);

        $dbal = self::createStub(Connection::class);
        $dbal->method('isTransactionActive')->willReturnCallback(static fn(): bool => $state->nesting > 0);
        $dbal->method('getTransactionNestingLevel')->willReturnCallback(static fn(): int => $state->nesting);
        $dbal->method('beginTransaction')->willReturnCallback(static function () use ($state): void {
            $state->nesting++;
            $state->record('dbal:begin:' . $state->nesting);
        });
        $dbal->method('commit')->willReturnCallback(static function () use ($state): void {
            $state->record('dbal:commit:' . $state->nesting);
            if ($state->failCommitTimes > 0) {
                $state->failCommitTimes--;
                if (!$state->commitFailLeavesNestingIntact) {
                    $state->nesting--;
                }

                throw self::createDbalDriverException('commit failed');
            }
            $state->nesting--;
        });
        $dbal->method('rollBack')->willReturnCallback(static function () use ($state): void {
            $state->rollbackCalls++;
            $state->record('dbal:rollback:' . $state->nesting);
            $state->nesting--;
            if ($state->failRollbackTimes > 0) {
                $state->failRollbackTimes--;

                throw self::createDbalDriverException('rollback failed');
            }
        });

        return [$dbal, $state];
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

final class FakeDbalTransactionState
{
    public int $failCommitTimes = 0;

    public bool $commitFailLeavesNestingIntact = false;

    public int $failRollbackTimes = 0;

    public int $rollbackCalls = 0;

    /** @var list<string> */
    private array $events = [];

    public function __construct(
        public int $nesting = 0,
    ) {}

    public function record(string $event): void
    {
        $this->events[] = $event;
    }

    public function clearEvents(): void
    {
        $this->events = [];
    }

    /** @return list<string> */
    public function events(): array
    {
        return $this->events;
    }
}
