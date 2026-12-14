<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DbalUniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use Stringable;
use Throwable;

final class DbalConnectionLoggingTest extends TestCase
{
    public function testFailingSelectLogsErrorWithParameterizedSqlAndZeroBoundParams(): void
    {
        $sql = 'SELECT * FROM users WHERE email = ? AND role = ?';
        $params = ['alice@example.test', 'private-filter-val'];

        $dbal = self::createStub(Connection::class);
        $dbal->method('fetchAllAssociative')->willThrowException(
            self::createDbalDriverException('no such table: users', 42, $sql, $params),
        );

        $spy = new SpyLoggerChannelFactory();
        $clock = self::sequenceClock([10.0, 22.3456]);
        $conn = DbalConnection::fromDbal($dbal, $spy, 200, $clock);

        $caught = null;

        try {
            $conn->select($sql, $params);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            $caught = $e;
        }

        self::assertSame('An exception occurred while executing a query: no such table: users', $caught->getMessage());
        self::assertSame(42, $caught->getCode());
        self::assertNull($caught->getPrevious());

        self::assertCount(1, $spy->records());
        $record = $spy->record(0);
        self::assertSame('database', $record['channel']);
        self::assertSame('error', $record['level']);
        self::assertSame('Database query execution failed.', $record['message']);
        self::assertSame($caught, $record['context']['exception']);
        self::assertSame($sql, $record['context']['sql']);
        self::assertSame(12.346, $record['context']['duration_ms']);

        self::assertNoValueLeaked($record, 'alice@example.test');
        self::assertNoValueLeaked($record, 'private-filter-val');

        // Verify #[SensitiveParameter] prevents $params from leaking into DbalConnection::select stack frames
        foreach ($caught->getTrace() as $frame) {
            if (($frame['class'] ?? null) === DbalConnection::class && $frame['function'] === 'select') {
                foreach ($frame['args'] ?? [] as $arg) {
                    self::assertNotSame($params, $arg);
                }
            }
        }

        // Also verify credential scrubbing on QueryException drops raw previous exception
        $credDbal = self::createStub(Connection::class);
        $credDbal->method('fetchAllAssociative')->willThrowException(
            self::createDbalDriverException('connection lost to pgsql://app:demo-select-pass@db.local/app'),
        );
        $credConn = DbalConnection::fromDbal($credDbal, $spy, 200, self::sequenceClock([0.0, 2.0]));

        try {
            $credConn->select($sql, $params);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertNull($e->getPrevious());
            self::assertStringContainsString('pgsql://app:[REDACTED]@db.local/app', $e->getMessage());
            self::assertStringNotContainsString('demo-select-pass', $e->getMessage());
        }

        self::assertCount(2, $spy->records());
        self::assertNoValueLeaked($spy->record(1), 'demo-select-pass');
    }

    public function testFailingExecuteLogsErrorForGenericAndUniqueConstraintFailuresWithoutBoundParams(): void
    {
        $spy = new SpyLoggerChannelFactory();

        // 1. Unique constraint violation with negative clock delta clamped to 0.0
        $uniqueSql = 'INSERT INTO users (email, note) VALUES (:email, :note)';
        $uniqueParams = ['email' => 'bob@example.test', 'note' => 'private-note-99'];
        $uniqueDbal = self::createStub(Connection::class);
        $uniqueDbal->method('executeStatement')->willThrowException(
            self::createDbalUniqueException('UNIQUE constraint failed: users.email', 19, $uniqueSql, $uniqueParams),
        );

        $uniqueConn = DbalConnection::fromDbal($uniqueDbal, $spy, 200, self::sequenceClock([100.0, 95.0]));
        $uniqueCaught = null;

        try {
            $uniqueConn->execute($uniqueSql, $uniqueParams);
            self::fail('Expected UniqueConstraintViolationException.');
        } catch (UniqueConstraintViolationException $e) {
            $uniqueCaught = $e;
        }

        self::assertSame(19, $uniqueCaught->getCode());
        self::assertNull($uniqueCaught->getPrevious());
        self::assertCount(1, $spy->records());
        $first = $spy->record(0);
        self::assertSame('database', $first['channel']);
        self::assertSame('error', $first['level']);
        self::assertSame('Database query execution failed.', $first['message']);
        self::assertSame($uniqueCaught, $first['context']['exception']);
        self::assertSame($uniqueSql, $first['context']['sql']);
        self::assertSame(0.0, $first['context']['duration_ms']);
        self::assertNoValueLeaked($first, 'bob@example.test');
        self::assertNoValueLeaked($first, 'private-note-99');

        // 2. Generic DBAL query failure on execute()
        $updateSql = 'UPDATE users SET bio = ? WHERE id = ?';
        $updateParams = ['hidden-bio-value', 7];
        $genericDbal = self::createStub(Connection::class);
        $genericDbal->method('executeStatement')->willThrowException(
            self::createDbalDriverException('syntax error near UPDATE', 7, $updateSql, $updateParams),
        );

        $genericConn = DbalConnection::fromDbal($genericDbal, $spy, 200, self::sequenceClock([5.0, 18.25]));
        $genericCaught = null;

        try {
            $genericConn->execute($updateSql, $updateParams);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            $genericCaught = $e;
        }

        self::assertSame(7, $genericCaught->getCode());
        self::assertCount(2, $spy->records());
        $second = $spy->record(1);
        self::assertSame('database', $second['channel']);
        self::assertSame('error', $second['level']);
        self::assertSame('Database query execution failed.', $second['message']);
        self::assertSame($genericCaught, $second['context']['exception']);
        self::assertSame($updateSql, $second['context']['sql']);
        self::assertSame(13.25, $second['context']['duration_ms']);
        self::assertNoValueLeaked($second, 'hidden-bio-value');
    }

    public function testSlowQueryLogsWarningAtExactThresholdAndAboveForSelectAndExecute(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturn([['id' => 1]]);
        $dbal->method('executeStatement')->willReturn(1);

        $spy = new SpyLoggerChannelFactory();
        $clock = self::sequenceClock([
            0.0,
            199.999, // select below threshold -> no warning
            10.0,
            210.0,   // select at exact 200.0ms boundary -> warning
            0.0,
            50.0,    // execute below threshold -> no warning
            100.0,
            350.5,   // execute above threshold (250.5ms) -> warning
        ]);

        $conn = DbalConnection::fromDbal($dbal, $spy, 200, $clock);

        $fastSql = 'SELECT * FROM users WHERE email = ?';
        self::assertSame([['id' => 1]], $conn->select($fastSql, ['fast@example.test']));
        self::assertSame([], $spy->records());

        $boundarySql = 'SELECT * FROM users WHERE email = ? AND status = ?';
        self::assertSame([['id' => 1]], $conn->select($boundarySql, ['boundary@example.test', 'active']));
        self::assertCount(1, $spy->records());
        $first = $spy->record(0);
        self::assertSame('database', $first['channel']);
        self::assertSame('warning', $first['level']);
        self::assertSame('Slow database query detected.', $first['message']);
        self::assertSame($boundarySql, $first['context']['sql']);
        self::assertSame(200.0, $first['context']['duration_ms']);
        self::assertSame(200, $first['context']['threshold_ms']);
        self::assertNoValueLeaked($first, 'boundary@example.test');

        self::assertSame(1, $conn->execute('UPDATE users SET last_seen = ? WHERE id = ?', ['2026-12-13', 1]));
        self::assertCount(1, $spy->records());

        $slowUpdateSql = 'UPDATE users SET bio = ? WHERE email = ?';
        self::assertSame(1, $conn->execute($slowUpdateSql, ['confidential-bio', 'slow@example.test']));
        self::assertCount(2, $spy->records());
        $second = $spy->record(1);
        self::assertSame('database', $second['channel']);
        self::assertSame('warning', $second['level']);
        self::assertSame('Slow database query detected.', $second['message']);
        self::assertSame($slowUpdateSql, $second['context']['sql']);
        self::assertSame(250.5, $second['context']['duration_ms']);
        self::assertSame(200, $second['context']['threshold_ms']);
        self::assertNoValueLeaked($second, 'confidential-bio');
        self::assertNoValueLeaked($second, 'slow@example.test');
    }

    public function testSlowQueryThresholdZeroSuppressesSlowQueryWarnings(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturn([]);
        $dbal->method('executeStatement')->willReturn(0);

        $spy = new SpyLoggerChannelFactory();
        $clock = self::sequenceClock([0.0, 5000.0, 0.0, 8000.0]);
        $conn = DbalConnection::fromDbal($dbal, $spy, 0, $clock);

        self::assertSame([], $conn->select('SELECT * FROM users WHERE id = ?', [1]));
        self::assertSame(0, $conn->execute('DELETE FROM users WHERE id = ?', [1]));
        self::assertSame([], $spy->records());

        // Also ensure fromDsn accepts threshold 0 without throwing
        $sqlite = DbalConnection::fromDsn('sqlite::memory:', [], $spy, 0);
        self::assertInstanceOf(DbalConnection::class, $sqlite);
        self::assertSame([], $spy->records());
    }

    public function testNegativeSlowQueryThresholdIsRejected(): void
    {
        $dbal = self::createStub(Connection::class);
        $spy = new SpyLoggerChannelFactory();

        try {
            DbalConnection::fromDbal($dbal, null, -1);
            self::fail('Expected DatabaseException for negative slowQueryThresholdMs in fromDbal.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('-1', $e->getMessage());
        }

        try {
            DbalConnection::fromDsn('   ', [], $spy, -1);
            self::fail('Expected DatabaseException for negative slowQueryThresholdMs in fromDsn.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('-1', $e->getMessage());
        }

        // Invalid threshold must fail before connection attempt or error logging
        self::assertSame([], $spy->records());
    }

    public function testConnectionFailuresLogErrorWithoutLeakingDsnCredentials(): void
    {
        $spy = new SpyLoggerChannelFactory();

        // 1. Empty DSN
        try {
            DbalConnection::fromDsn('   ', [], $spy);
            self::fail('Expected DatabaseException for empty DSN.');
        } catch (DatabaseException $e) {
            self::assertSame('Database DSN cannot be empty.', $e->getMessage());
        }

        self::assertCount(1, $spy->records());
        $emptyRecord = $spy->record(0);
        self::assertSame('database', $emptyRecord['channel']);
        self::assertSame('error', $emptyRecord['level']);
        self::assertSame('Database connection failed.', $emptyRecord['message']);
        self::assertInstanceOf(DatabaseException::class, $emptyRecord['context']['exception']);
        self::assertIsFloat($emptyRecord['context']['duration_ms']);
        self::assertGreaterThanOrEqual(0.0, $emptyRecord['context']['duration_ms']);
        self::assertLessThan(10_000.0, $emptyRecord['context']['duration_ms']);
        self::assertArrayNotHasKey('sql', $emptyRecord['context']);

        // 2. Unknown scheme with embedded URL credentials
        try {
            DbalConnection::fromDsn('unknown_driver://appuser:demo-pass-123@db.internal:5432/phrame', [], $spy);
            self::fail('Expected DatabaseException for unknown driver DSN.');
        } catch (DatabaseException) {
            $this->addToAssertionCount(1);
        }

        self::assertCount(2, $spy->records());
        $unknownRecord = $spy->record(1);
        self::assertSame('database', $unknownRecord['channel']);
        self::assertSame('error', $unknownRecord['level']);
        self::assertSame('Database connection failed.', $unknownRecord['message']);
        self::assertInstanceOf(DatabaseException::class, $unknownRecord['context']['exception']);
        self::assertNoValueLeaked($unknownRecord, 'demo-pass-123');

        // 3. Malformed DSN with credentials
        try {
            DbalConnection::fromDsn('://bad:demo-pass-456@host', [], $spy);
            self::fail('Expected DatabaseException for malformed DSN.');
        } catch (DatabaseException) {
            $this->addToAssertionCount(1);
        }

        self::assertCount(3, $spy->records());
        $malformedRecord = $spy->record(2);
        self::assertSame('error', $malformedRecord['level']);
        self::assertNoValueLeaked($malformedRecord, 'demo-pass-456');

        // 4. Lazy connection failure in driverName() carrying URL, key=value, and query-string credentials
        $rawError = 'Failed connecting to PGSQL://appuser:demo-url-pass@db.local:5432/app, '
            . 'pdo_pgsql://:demo-empty-user-pass@db.local/app, '
            . 'pgsql:host=db;password=demo-kv-pass;dbname=app, '
            . "PASSWORD='quoted pass', pwd=\"double pass\", passwd=plain-pass, "
            . 'mysql://db.local/app?user=u&password=demo-qs-pass&charset=utf8mb4';

        $dbal = self::createStub(Connection::class);
        $dbal->method('getDatabasePlatform')->willThrowException(
            self::createDbalDriverException($rawError, 55),
        );

        $conn = DbalConnection::fromDbal($dbal, $spy, 200, self::sequenceClock([1.0, 6.5]));
        $caught = null;

        try {
            $conn->driverName();
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            $caught = $e;
        }

        self::assertSame(55, $caught->getCode());
        // Raw credential-bearing previous exception must be dropped when redaction occurs
        self::assertNull($caught->getPrevious());
        self::assertStringContainsString('PGSQL://appuser:[REDACTED]@db.local:5432/app', $caught->getMessage());
        self::assertStringContainsString('pdo_pgsql://:[REDACTED]@db.local/app', $caught->getMessage());
        self::assertStringContainsString('pgsql:host=db;password=[REDACTED];dbname=app', $caught->getMessage());
        self::assertStringContainsString('PASSWORD=[REDACTED]', $caught->getMessage());
        self::assertStringContainsString('pwd=[REDACTED]', $caught->getMessage());
        self::assertStringContainsString('passwd=[REDACTED]', $caught->getMessage());
        self::assertStringContainsString('mysql://db.local/app?user=u&password=[REDACTED]&charset=utf8mb4', $caught->getMessage());

        self::assertCount(4, $spy->records());
        $record = $spy->record(3);
        self::assertSame('database', $record['channel']);
        self::assertSame('error', $record['level']);
        self::assertSame('Database connection failed.', $record['message']);
        self::assertSame($caught, $record['context']['exception']);
        self::assertSame(5.5, $record['context']['duration_ms']);
        self::assertArrayNotHasKey('sql', $record['context']);

        foreach (['demo-url-pass', 'demo-empty-user-pass', 'demo-kv-pass', 'quoted pass', 'double pass', 'plain-pass', 'demo-qs-pass'] as $secret) {
            self::assertNoValueLeaked($record, $secret);
        }
    }

    public function testRollbackAndTransactionFailuresLogErrorWithoutLeakingCredentials(): void
    {
        $spy = new SpyLoggerChannelFactory();

        // 1. Direct rollback() failure with DSN credentials in exception message
        $rollbackDbal = self::createStub(Connection::class);
        $rollbackDbal->method('rollBack')->willThrowException(
            self::createDbalDriverException('Lost connection to pgsql://appuser:demo-rb-pass@db.local/app during ROLLBACK', 101),
        );

        $rollbackConn = DbalConnection::fromDbal($rollbackDbal, $spy, 200, self::sequenceClock([2.0, 9.25]));
        $rbCaught = null;

        try {
            $rollbackConn->rollback();
            self::fail('Expected TransactionException.');
        } catch (TransactionException $e) {
            $rbCaught = $e;
        }

        self::assertSame(101, $rbCaught->getCode());
        self::assertNull($rbCaught->getPrevious());
        self::assertStringContainsString('pgsql://appuser:[REDACTED]@db.local/app', $rbCaught->getMessage());
        self::assertCount(1, $spy->records());
        $rbRecord = $spy->record(0);
        self::assertSame('database', $rbRecord['channel']);
        self::assertSame('error', $rbRecord['level']);
        self::assertSame('Database transaction rollback failed.', $rbRecord['message']);
        self::assertSame($rbCaught, $rbRecord['context']['exception']);
        self::assertSame(7.25, $rbRecord['context']['duration_ms']);
        self::assertArrayNotHasKey('sql', $rbRecord['context']);
        self::assertNoValueLeaked($rbRecord, 'demo-rb-pass');

        // 2. Rollback failure inside transactional() logs at error while still preserving original exception
        $txDbal = self::createStub(Connection::class);
        $txDbal->method('isTransactionActive')->willReturn(true);
        $txDbal->method('rollBack')->willThrowException(
            self::createDbalDriverException('rollback failed for mysql://u:demo-tx-pass@127.0.0.1/app'),
        );

        $txConn = DbalConnection::fromDbal($txDbal, $spy, 200, self::sequenceClock([1.0, 2.0, 3.0, 4.0]));
        $domainError = new RuntimeException('primary domain error');
        $caughtDomain = null;

        try {
            $txConn->transactional(static function () use ($domainError): void {
                throw $domainError;
            });
        } catch (RuntimeException $e) {
            $caughtDomain = $e;
        }

        self::assertSame($domainError, $caughtDomain);
        self::assertCount(2, $spy->records());
        $txRbRecord = $spy->record(1);
        self::assertSame('database', $txRbRecord['channel']);
        self::assertSame('error', $txRbRecord['level']);
        self::assertSame('Database transaction rollback failed.', $txRbRecord['message']);
        self::assertNoValueLeaked($txRbRecord, 'demo-tx-pass');

        // 3. beginTransaction(), commit(), and lastInsertId() failures also log at error
        $beginDbal = self::createStub(Connection::class);
        $beginDbal->method('beginTransaction')->willThrowException(self::createDbalDriverException('begin failed'));
        try {
            DbalConnection::fromDbal($beginDbal, $spy, 200, self::sequenceClock([0.0, 3.5]))->beginTransaction();
            self::fail('Expected TransactionException.');
        } catch (TransactionException $e) {
            self::assertNull($e->getPrevious());
        }
        self::assertCount(3, $spy->records());
        $beginRecord = $spy->record(2);
        self::assertSame('Database transaction begin failed.', $beginRecord['message']);
        self::assertSame(3.5, $beginRecord['context']['duration_ms']);

        $commitDbal = self::createStub(Connection::class);
        $commitDbal->method('commit')->willThrowException(self::createDbalDriverException('commit failed'));
        try {
            DbalConnection::fromDbal($commitDbal, $spy, 200, self::sequenceClock([0.0, 4.5]))->commit();
            self::fail('Expected TransactionException.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }
        self::assertCount(4, $spy->records());
        $commitRecord = $spy->record(3);
        self::assertSame('Database transaction commit failed.', $commitRecord['message']);
        self::assertSame(4.5, $commitRecord['context']['duration_ms']);

        $idDbal = self::createStub(Connection::class);
        $idDbal->method('lastInsertId')->willThrowException(self::createDbalDriverException('lastInsertId failed'));
        try {
            DbalConnection::fromDbal($idDbal, $spy, 200, self::sequenceClock([0.0, 2.5]))->lastInsertId();
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException) {
            $this->addToAssertionCount(1);
        }
        self::assertCount(5, $spy->records());
        $idRecord = $spy->record(4);
        self::assertSame('Database lastInsertId lookup failed.', $idRecord['message']);
        self::assertSame(2.5, $idRecord['context']['duration_ms']);

        // 4. Leaked DBAL exceptions inside transactional() also scrub credentials
        $leakedDbal = self::createStub(Connection::class);
        $leakedDbal->method('isTransactionActive')->willReturn(false);
        $leakedConn = DbalConnection::fromDbal($leakedDbal, $spy);

        $caughtUnique = null;

        try {
            $leakedConn->transactional(static function (): void {
                throw self::createDbalUniqueException('conflict on pgsql://u:demo-leak-1@host/db');
            });
        } catch (UniqueConstraintViolationException $e) {
            $caughtUnique = $e;
        }

        self::assertInstanceOf(UniqueConstraintViolationException::class, $caughtUnique);
        self::assertStringNotContainsString('demo-leak-1', $caughtUnique->getMessage());
        self::assertStringContainsString('[REDACTED]', $caughtUnique->getMessage());
        self::assertNull($caughtUnique->getPrevious());

        $caughtDb = null;

        try {
            $leakedConn->transactional(static function (): void {
                throw self::createDbalDriverException('driver fail on mysql://u:demo-leak-2@host/db');
            });
        } catch (DatabaseException $e) {
            $caughtDb = $e;
        }

        self::assertInstanceOf(DatabaseException::class, $caughtDb);
        self::assertStringNotContainsString('demo-leak-2', $caughtDb->getMessage());
        self::assertStringContainsString('[REDACTED]', $caughtDb->getMessage());
        self::assertNull($caughtDb->getPrevious());
    }

    public function testDefaultMonotonicClockLogsReasonableDurationWithoutSlowQueryNoiseOnFastQueries(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('executeStatement')->willReturn(1);
        $dbal->method('fetchAllAssociative')->willReturn([['id' => 1, 'email' => 'fast-user@example.test']]);

        $spy = new SpyLoggerChannelFactory();
        $conn = DbalConnection::fromDbal($dbal, $spy, 1000);

        self::assertSame(1, $conn->execute('INSERT INTO items (id, email) VALUES (?, ?)', [1, 'fast-user@example.test']));
        $rows = $conn->select('SELECT id, email FROM items WHERE email = ?', ['fast-user@example.test']);

        self::assertSame([['id' => 1, 'email' => 'fast-user@example.test']], $rows);
        // Fast queries must NOT emit info or slow-query warning logs (also kills hrtime Division -> Multiplication mutant)
        self::assertSame([], $spy->records());

        $failingDbal = self::createStub(Connection::class);
        $failingDbal->method('fetchAllAssociative')->willThrowException(
            self::createDbalDriverException('missing table', 0, 'SELECT * FROM missing_items WHERE email = ?'),
        );
        $failingConn = DbalConnection::fromDbal($failingDbal, $spy, 1000);
        $badSql = 'SELECT * FROM missing_items WHERE email = ?';

        try {
            $failingConn->select($badSql, ['never-log-this@example.test']);
            self::fail('Expected QueryException.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        self::assertCount(1, $spy->records());
        $record = $spy->record(0);
        self::assertSame('database', $record['channel']);
        self::assertSame('error', $record['level']);
        self::assertSame($badSql, $record['context']['sql']);
        self::assertIsFloat($record['context']['duration_ms']);
        self::assertGreaterThanOrEqual(0.0, $record['context']['duration_ms']);
        self::assertLessThan(1000.0, $record['context']['duration_ms']);
        self::assertNoValueLeaked($record, 'never-log-this@example.test');
    }

    public function testRealSqliteIntegrationLogsFailingQueryWithoutBoundParams(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $spy = new SpyLoggerChannelFactory();
        $conn = DbalConnection::fromDsn('sqlite::memory:', [], $spy, 1000);

        $conn->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, email TEXT NOT NULL)');
        $conn->execute('INSERT INTO items (id, email) VALUES (?, ?)', [1, 'sqlite-user@example.test']);
        $rows = $conn->select('SELECT id, email FROM items WHERE email = ?', ['sqlite-user@example.test']);

        self::assertSame([['id' => 1, 'email' => 'sqlite-user@example.test']], $rows);
        self::assertSame([], $spy->records());

        $badSql = 'SELECT * FROM missing_sqlite_items WHERE email = ?';

        try {
            $conn->select($badSql, ['sqlite-private@example.test']);
            self::fail('Expected QueryException.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        self::assertCount(1, $spy->records());
        $record = $spy->record(0);
        self::assertSame('database', $record['channel']);
        self::assertSame('error', $record['level']);
        self::assertSame($badSql, $record['context']['sql']);
        self::assertNoValueLeaked($record, 'sqlite-private@example.test');
    }

    public function testBindValueDriverFailureDoesNotLeakBoundParamsViaPreviousExceptionTrace(): void
    {
        $sql = 'SELECT * FROM users WHERE email = ?';
        $boundSecret = 'bind-secret-99';

        // Simulate a DBAL Driver/PDO bindValue($param, $value) failure where $value sits in the driver stack trace
        $createBindFailure = static function (int $position, string $value) use ($sql): DriverException {
            $driverException = new class ('SQLSTATE[HY093]: Invalid parameter number', 'HY093', 93) extends AbstractException {};

            return new DriverException($driverException, new Query($sql, [$position => $value], []));
        };

        $dbalException = $createBindFailure(1, $boundSecret);
        self::assertSame([1 => $boundSecret], $dbalException->getQuery()?->getParams());
        if (ini_get('zend.exception_ignore_args') === '0') {
            self::assertSame([1, $boundSecret], $dbalException->getTrace()[0]['args'] ?? null);
        }

        $dbal = self::createStub(Connection::class);
        $dbal->method('fetchAllAssociative')->willThrowException($dbalException);
        $dbal->method('executeStatement')->willThrowException($dbalException);

        $spy = new SpyLoggerChannelFactory();
        $conn = DbalConnection::fromDbal($dbal, $spy, 200, self::sequenceClock([0.0, 4.0, 0.0, 5.0]));

        $selectCaught = null;

        try {
            $conn->select($sql, [$boundSecret]);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            $selectCaught = $e;
        }

        self::assertNull($selectCaught->getPrevious());
        self::assertStringNotContainsString($boundSecret, $selectCaught->getTraceAsString());
        self::assertCount(1, $spy->records());
        self::assertNoValueLeaked($spy->record(0), $boundSecret);

        $executeCaught = null;

        try {
            $conn->execute($sql, [$boundSecret]);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            $executeCaught = $e;
        }

        self::assertNull($executeCaught->getPrevious());
        self::assertStringNotContainsString($boundSecret, $executeCaught->getTraceAsString());
        self::assertCount(2, $spy->records());
        self::assertNoValueLeaked($spy->record(1), $boundSecret);
    }

    public function testQueryBuilderLazyPlatformConnectionFailureLogsErrorWithoutLeakingCredentials(): void
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('getDatabasePlatform')->willThrowException(
            self::createDbalDriverException('Connection refused for pgsql://app:demo-qb-pass@db.local:5432/app', 77),
        );

        $spy = new SpyLoggerChannelFactory();
        $conn = DbalConnection::fromDbal($dbal, $spy, 200, self::sequenceClock([10.0, 18.75]));

        $caught = null;

        try {
            $conn->query()->table('users')->where('email', '=', 'qb-user@example.test')->get();
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            $caught = $e;
        }

        self::assertSame(77, $caught->getCode());
        self::assertNull($caught->getPrevious());
        self::assertStringContainsString('pgsql://app:[REDACTED]@db.local:5432/app', $caught->getMessage());
        self::assertStringNotContainsString('demo-qb-pass', $caught->getMessage());

        self::assertCount(1, $spy->records());
        $record = $spy->record(0);
        self::assertSame('database', $record['channel']);
        self::assertSame('error', $record['level']);
        self::assertSame('Database connection failed.', $record['message']);
        self::assertSame($caught, $record['context']['exception']);
        self::assertSame(8.75, $record['context']['duration_ms']);
        self::assertArrayNotHasKey('sql', $record['context']);
        self::assertNoValueLeaked($record, 'demo-qb-pass');
        self::assertNoValueLeaked($record, 'qb-user@example.test');
    }

    public function testParameterValidationErrorsMaskSensitiveArgumentsInStackTrace(): void
    {
        foreach (['select' => 'params', 'execute' => 'params', 'normalizeParams' => 'params', 'inferParameterType' => 'value'] as $methodName => $paramName) {
            $reflection = new ReflectionMethod(DbalConnection::class, $methodName);
            $matched = false;
            foreach ($reflection->getParameters() as $parameter) {
                if ($parameter->getName() === $paramName) {
                    $matched = true;
                    self::assertNotEmpty(
                        $parameter->getAttributes(SensitiveParameter::class),
                        sprintf('Expected #[SensitiveParameter] on DbalConnection::%s($%s).', $methodName, $paramName),
                    );
                }
            }
            self::assertTrue($matched);
        }

        $dbal = self::createStub(Connection::class);
        $conn = DbalConnection::fromDbal($dbal);
        $invalidParams = [0 => 'sensitive-mixed-val', 'email' => 'alice@example.test'];

        try {
            $conn->select('SELECT 1', $invalidParams);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertStringNotContainsString('sensitive-mixed-val', $e->getTraceAsString());
            foreach ($e->getTrace() as $frame) {
                if (($frame['class'] ?? null) === DbalConnection::class) {
                    foreach ($frame['args'] ?? [] as $arg) {
                        self::assertNotSame($invalidParams, $arg);
                    }
                }
            }
        }

        $badValue = ['nested-sensitive'];

        try {
            $conn->select('SELECT 1', [$badValue]);
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertStringNotContainsString('nested-sensitive', $e->getTraceAsString());
            foreach ($e->getTrace() as $frame) {
                if (($frame['class'] ?? null) === DbalConnection::class && $frame['function'] === 'inferParameterType') {
                    foreach ($frame['args'] ?? [] as $arg) {
                        self::assertNotSame($badValue, $arg);
                    }
                }
            }
        }
    }

    public function testSchemaBuilderLazyConnectionFailuresLogErrorWithoutLeakingCredentials(): void
    {
        $spy = new SpyLoggerChannelFactory();
        $secret = 'demo-schema-conn-pass';
        $kvSecret = 'demo-schema-kv-pass';

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willThrowException(
            self::createDbalDriverException(
                sprintf('Connection refused for pgsql://app:%s@db.local:5432/app; password=%s', $secret, $kvSecret),
                81,
            ),
        );

        $clock = self::sequenceClock([
            10.0, 14.25,  // createTable
            20.0, 26.5,   // alterTable
            30.0, 33.75,  // dropTableIfExists
            40.0, 41.125, // hasTable
            50.0, 59.0,   // hasColumn
        ]);
        $conn = DbalConnection::fromDbal($dbal, $spy, 200, $clock);
        $schema = $conn->schema();

        $cases = [
            [
                static fn() => $schema->createTable('users', static function (TableBlueprint $b): void {
                    $b->column('id', ColumnType::Integer);
                }),
                4.25,
            ],
            [
                static fn() => $schema->alterTable('users', static function (TableBlueprint $b): void {
                    $b->column('email', ColumnType::String);
                }),
                6.5,
            ],
            [
                static fn() => $schema->dropTableIfExists('users'),
                3.75,
            ],
            [
                static fn() => $schema->hasTable('users'),
                1.125,
            ],
            [
                static fn() => $schema->hasColumn('users', 'id'),
                9.0,
            ],
        ];

        foreach ($cases as $index => [$operation, $expectedDurationMs]) {
            $caught = null;

            try {
                $operation();
                self::fail('Expected SchemaException.');
            } catch (SchemaException $e) {
                $caught = $e;
            }

            self::assertSame(81, $caught->getCode());
            self::assertNull($caught->getPrevious());
            self::assertStringContainsString('pgsql://app:[REDACTED]@db.local:5432/app', $caught->getMessage());
            self::assertStringContainsString('password=[REDACTED]', $caught->getMessage());
            self::assertStringNotContainsString($secret, $caught->getMessage());
            self::assertStringNotContainsString($kvSecret, $caught->getMessage());

            self::assertCount($index + 1, $spy->records());
            $record = $spy->record($index);
            self::assertSame('database', $record['channel']);
            self::assertSame('error', $record['level']);
            self::assertSame('Database connection failed.', $record['message']);
            self::assertSame($caught, $record['context']['exception']);
            self::assertSame($expectedDurationMs, $record['context']['duration_ms']);
            self::assertArrayNotHasKey('sql', $record['context']);
            self::assertNoValueLeaked($record, $secret);
            self::assertNoValueLeaked($record, $kvSecret);
        }

        // Also cover lazy getDatabasePlatform() failure inside dropTableIfExists()
        $platformSecret = 'demo-drop-platform-pass';
        $dropManager = self::createStub(AbstractSchemaManager::class);
        $dropManager->method('introspectTableNames')->willReturn([OptionallyQualifiedName::quoted('users')]);

        $dropDbal = self::createStub(Connection::class);
        $dropDbal->method('createSchemaManager')->willReturn($dropManager);
        $dropDbal->method('getDatabasePlatform')->willThrowException(
            self::createDbalDriverException(
                sprintf('Platform lookup failed for mysql://root:%s@db.local:3306/app', $platformSecret),
                82,
            ),
        );

        $dropConn = DbalConnection::fromDbal($dropDbal, $spy, 200, self::sequenceClock([5.0, 12.75]));
        $dropCaught = null;

        try {
            $dropConn->schema()->dropTableIfExists('users');
            self::fail('Expected SchemaException.');
        } catch (SchemaException $e) {
            $dropCaught = $e;
        }

        self::assertSame(82, $dropCaught->getCode());
        self::assertNull($dropCaught->getPrevious());
        self::assertStringContainsString('mysql://root:[REDACTED]@db.local:3306/app', $dropCaught->getMessage());
        self::assertStringNotContainsString($platformSecret, $dropCaught->getMessage());

        self::assertCount(6, $spy->records());
        $dropRecord = $spy->record(5);
        self::assertSame('database', $dropRecord['channel']);
        self::assertSame('error', $dropRecord['level']);
        self::assertSame('Database connection failed.', $dropRecord['message']);
        self::assertSame($dropCaught, $dropRecord['context']['exception']);
        self::assertSame(7.75, $dropRecord['context']['duration_ms']);
        self::assertArrayNotHasKey('sql', $dropRecord['context']);
        self::assertNoValueLeaked($dropRecord, $platformSecret);
    }

    public function testSchemaBuilderDdlAndIntrospectionFailuresLogErrorWithoutLeakingCredentials(): void
    {
        $spy = new SpyLoggerChannelFactory();
        $secret = 'demo-ddl-pass-99';
        $ddlException = self::createDbalDriverException(
            sprintf('DDL failed on pgsql://app:%s@db.local/app (pwd="quoted-ddl-secret")', $secret),
            91,
            'CREATE TABLE users (id INT)',
        );

        // 1. createTable() DDL failure
        $createManager = self::createStub(AbstractSchemaManager::class);
        $createManager->method('createTable')->willThrowException($ddlException);
        $createDbal = self::createStub(Connection::class);
        $createDbal->method('createSchemaManager')->willReturn($createManager);

        // 2. alterTable() introspection failure
        $alterIntrospectManager = self::createStub(AbstractSchemaManager::class);
        $alterIntrospectManager->method('introspectTableByQuotedName')->willThrowException($ddlException);
        $alterIntrospectDbal = self::createStub(Connection::class);
        $alterIntrospectDbal->method('createSchemaManager')->willReturn($alterIntrospectManager);

        // 3. alterTable() DDL execution failure
        $existingTable = Table::editor()
            ->setQuotedName('users')
            ->addColumn(Column::editor()->setQuotedName('id')->setTypeName(Types::INTEGER)->create())
            ->create();
        $alterExecManager = self::createStub(AbstractSchemaManager::class);
        $alterExecManager->method('introspectTableByQuotedName')->willReturn($existingTable);
        $alterExecManager->method('createComparator')->willReturn(new Comparator(new SQLitePlatform()));
        $alterExecManager->method('alterTable')->willThrowException($ddlException);
        $alterExecDbal = self::createStub(Connection::class);
        $alterExecDbal->method('createSchemaManager')->willReturn($alterExecManager);

        // 4. dropTableIfExists() introspection failure
        $dropIntrospectManager = self::createStub(AbstractSchemaManager::class);
        $dropIntrospectManager->method('introspectTableNames')->willThrowException($ddlException);
        $dropIntrospectDbal = self::createStub(Connection::class);
        $dropIntrospectDbal->method('createSchemaManager')->willReturn($dropIntrospectManager);

        // 5. dropTableIfExists() DDL failure
        $dropExecManager = self::createStub(AbstractSchemaManager::class);
        $dropExecManager->method('introspectTableNames')->willReturn([OptionallyQualifiedName::quoted('users')]);
        $dropExecManager->method('dropTable')->willThrowException($ddlException);
        $dropExecDbal = self::createStub(Connection::class);
        $dropExecDbal->method('createSchemaManager')->willReturn($dropExecManager);
        $dropExecDbal->method('getDatabasePlatform')->willReturn(new SQLitePlatform());

        // 6. hasTable() introspection failure
        $hasTableManager = self::createStub(AbstractSchemaManager::class);
        $hasTableManager->method('introspectTableNames')->willThrowException($ddlException);
        $hasTableDbal = self::createStub(Connection::class);
        $hasTableDbal->method('createSchemaManager')->willReturn($hasTableManager);

        // 7. hasColumn() introspection failure
        $hasColumnManager = self::createStub(AbstractSchemaManager::class);
        $hasColumnManager->method('introspectTableColumnsByQuotedName')->willThrowException($ddlException);
        $hasColumnDbal = self::createStub(Connection::class);
        $hasColumnDbal->method('createSchemaManager')->willReturn($hasColumnManager);

        $cases = [
            [
                $createDbal,
                [1.0, 4.5],
                3.5,
                static fn(DbalConnection $conn) => $conn->schema()->createTable('users', static function (TableBlueprint $b): void {
                    $b->column('id', ColumnType::Integer);
                }),
            ],
            [
                $alterIntrospectDbal,
                [10.0, 15.25],
                5.25,
                static fn(DbalConnection $conn) => $conn->schema()->alterTable('users', static function (TableBlueprint $b): void {
                    $b->column('email', ColumnType::String);
                }),
            ],
            [
                $alterExecDbal,
                [2.0, 11.75],
                9.75,
                static fn(DbalConnection $conn) => $conn->schema()->alterTable('users', static function (TableBlueprint $b): void {
                    $b->column('email', ColumnType::String);
                }),
            ],
            [
                $dropIntrospectDbal,
                [0.0, 2.5],
                2.5,
                static fn(DbalConnection $conn) => $conn->schema()->dropTableIfExists('users'),
            ],
            [
                $dropExecDbal,
                [5.0, 13.0],
                8.0,
                static fn(DbalConnection $conn) => $conn->schema()->dropTableIfExists('users'),
            ],
            [
                $hasTableDbal,
                [1.0, 2.25],
                1.25,
                static fn(DbalConnection $conn) => $conn->schema()->hasTable('users'),
            ],
            [
                $hasColumnDbal,
                [3.0, 6.125],
                3.125,
                static fn(DbalConnection $conn) => $conn->schema()->hasColumn('users', 'id'),
            ],
        ];

        foreach ($cases as $index => [$dbal, $ticks, $expectedDurationMs, $operation]) {
            $conn = DbalConnection::fromDbal($dbal, $spy, 200, self::sequenceClock($ticks));
            $caught = null;

            try {
                $operation($conn);
                self::fail('Expected SchemaException.');
            } catch (SchemaException $e) {
                $caught = $e;
            }

            self::assertSame(91, $caught->getCode());
            self::assertNull($caught->getPrevious());
            self::assertStringContainsString('pgsql://app:[REDACTED]@db.local/app', $caught->getMessage());
            self::assertStringContainsString('pwd=[REDACTED]', $caught->getMessage());
            self::assertStringNotContainsString($secret, $caught->getMessage());
            self::assertStringNotContainsString('quoted-ddl-secret', $caught->getMessage());

            self::assertCount($index + 1, $spy->records());
            $record = $spy->record($index);
            self::assertSame('database', $record['channel']);
            self::assertSame('error', $record['level']);
            self::assertSame('Database schema operation failed.', $record['message']);
            self::assertSame($caught, $record['context']['exception']);
            self::assertSame($expectedDurationMs, $record['context']['duration_ms']);
            self::assertArrayNotHasKey('sql', $record['context']);
            self::assertNoValueLeaked($record, $secret);
            self::assertNoValueLeaked($record, 'quoted-ddl-secret');
        }

        // 8. createTable() DBAL schema editor failure (primary key referencing undefined column) before createSchemaManager()
        $editorDbal = self::createStub(Connection::class);
        $editorConn = DbalConnection::fromDbal($editorDbal, $spy, 200, self::sequenceClock([1.0, 2.5]));
        $editorCaught = null;

        try {
            $editorConn->schema()->createTable('users', static function (TableBlueprint $b): void {
                $b->column('id', ColumnType::Integer);
                $b->primaryKey('missing_col');
            });
            self::fail('Expected SchemaException.');
        } catch (SchemaException $e) {
            $editorCaught = $e;
        }

        self::assertNull($editorCaught->getPrevious());
        self::assertCount(8, $spy->records());
        $editorRecord = $spy->record(7);
        self::assertSame('database', $editorRecord['channel']);
        self::assertSame('error', $editorRecord['level']);
        self::assertSame('Database schema operation failed.', $editorRecord['message']);
        self::assertSame($editorCaught, $editorRecord['context']['exception']);
        self::assertSame(1.5, $editorRecord['context']['duration_ms']);
        self::assertArrayNotHasKey('sql', $editorRecord['context']);
    }

    public function testSchemaBuilderHappyPathsValidationErrorsAndNullLoggerBehavior(): void
    {
        $spy = new SpyLoggerChannelFactory();
        $existingTable = Table::editor()
            ->setQuotedName('users')
            ->addColumn(Column::editor()->setQuotedName('id')->setTypeName(Types::INTEGER)->create())
            ->create();

        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableByQuotedName')->willReturn($existingTable);
        $schemaManager->method('createComparator')->willReturn(new Comparator(new SQLitePlatform()));
        $schemaManager->method('introspectTableNames')->willReturn([OptionallyQualifiedName::quoted('users')]);
        $schemaManager->method('introspectTableColumnsByQuotedName')->willReturn([
            Column::editor()->setQuotedName('id')->setTypeName(Types::INTEGER)->create(),
        ]);

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willReturn($schemaManager);
        $dbal->method('getDatabasePlatform')->willReturn(new SQLitePlatform());

        $conn = DbalConnection::fromDbal($dbal, $spy);
        $schema = $conn->schema();

        $schema->createTable('users', static function (TableBlueprint $b): void {
            $b->column('id', ColumnType::Integer);
        });
        $schema->alterTable('users', static function (TableBlueprint $b): void {
            $b->column('email', ColumnType::String);
        });
        self::assertTrue($schema->hasTable('users'));
        self::assertTrue($schema->hasColumn('users', 'id'));
        $schema->dropTableIfExists('users');

        // Client-side validation errors must not log database errors
        try {
            $schema->createTable('empty', static function (TableBlueprint $b): void {});
            self::fail('Expected SchemaException.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        try {
            $schema->hasTable('bad;table');
            self::fail('Expected SchemaException.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $spy->records());

        // Null logger still redacts credentials and drops raw DBAL previous exception
        $failingDbal = self::createStub(Connection::class);
        $failingDbal->method('createSchemaManager')->willThrowException(
            self::createDbalDriverException('Auth failed for pgsql://u:demo-null-logger-pass@db.local/app', 44),
        );

        try {
            DbalConnection::fromDbal($failingDbal)->schema()->hasTable('users');
            self::fail('Expected SchemaException.');
        } catch (SchemaException $e) {
            self::assertSame(44, $e->getCode());
            self::assertNull($e->getPrevious());
            self::assertStringContainsString('pgsql://u:[REDACTED]@db.local/app', $e->getMessage());
            self::assertStringNotContainsString('demo-null-logger-pass', $e->getMessage());
        }
    }

    /**
     * @param non-empty-list<float> $ticks
     * @return Closure(): float
     */
    private static function sequenceClock(array $ticks): Closure
    {
        $index = 0;
        $last = $ticks[array_key_last($ticks)];

        return static function () use ($ticks, $last, &$index): float {
            $value = $ticks[$index] ?? $last;
            $index++;

            return $value;
        };
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function createDbalDriverException(
        string $message,
        int $code = 0,
        string $sql = 'SELECT 1',
        array $params = [],
    ): DriverException {
        $driverException = new class ($message, null, $code) extends AbstractException {};

        return new DriverException($driverException, new Query($sql, $params, []));
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function createDbalUniqueException(
        string $message,
        int $code = 0,
        string $sql = 'INSERT',
        array $params = [],
    ): DbalUniqueConstraintViolationException {
        $driverException = new class ($message, null, $code) extends AbstractException {};

        return new DbalUniqueConstraintViolationException($driverException, new Query($sql, $params, []));
    }

    /**
     * @param array{channel: string, level: string, message: string, context: array<mixed>} $record
     */
    private static function assertNoValueLeaked(array $record, string $forbidden): void
    {
        self::assertStringNotContainsString($forbidden, $record['channel']);
        self::assertStringNotContainsString($forbidden, $record['level']);
        self::assertStringNotContainsString($forbidden, $record['message']);
        self::assertArrayDoesNotContainValue($record['context'], $forbidden);
    }

    /**
     * @param array<mixed> $data
     */
    private static function assertArrayDoesNotContainValue(array $data, string $forbidden): void
    {
        foreach ($data as $key => $value) {
            self::assertStringNotContainsString($forbidden, (string) $key);

            if (is_string($value)) {
                self::assertStringNotContainsString($forbidden, $value);
            } elseif (is_array($value)) {
                self::assertArrayDoesNotContainValue($value, $forbidden);
            } elseif ($value instanceof Throwable) {
                $current = $value;
                while ($current !== null) {
                    self::assertStringNotContainsString($forbidden, $current->getMessage());
                    self::assertStringNotContainsString($forbidden, $current->getTraceAsString());
                    $current = $current->getPrevious();
                }
            }
        }
    }
}

final class SpyLoggerChannelFactory implements LoggerChannelFactoryInterface
{
    /** @var list<array{channel: string, level: string, message: string, context: array<mixed>}> */
    private array $records = [];

    /** @var array<string, LoggerInterface> */
    private array $channels = [];

    public function channel(string $channel): LoggerInterface
    {
        return $this->channels[$channel] ??= new class ($channel, $this) extends AbstractLogger {
            public function __construct(
                private readonly string $channel,
                private readonly SpyLoggerChannelFactory $factory,
            ) {}

            /**
             * @param array<mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->factory->addRecord(
                    $this->channel,
                    is_scalar($level) ? (string) $level : get_debug_type($level),
                    (string) $message,
                    $context,
                );
            }
        };
    }

    /**
     * @param array<mixed> $context
     */
    public function addRecord(string $channel, string $level, string $message, array $context): void
    {
        $this->records[] = [
            'channel' => $channel,
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<array{channel: string, level: string, message: string, context: array<mixed>}>
     */
    public function records(): array
    {
        return $this->records;
    }

    /**
     * @return array{channel: string, level: string, message: string, context: array<mixed>}
     */
    public function record(int $index): array
    {
        return $this->records[$index];
    }
}
