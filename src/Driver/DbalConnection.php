<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DbalUniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tools\DsnParser;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use ReflectionClass;
use SensitiveParameter;
use Throwable;

final class DbalConnection implements ConnectionInterface
{
    public const string LOG_CHANNEL = 'database';
    public const int DEFAULT_SLOW_QUERY_THRESHOLD_MS = 200;

    /** @var array<string, string> */
    private const array SCHEME_MAPPING = [
        'sqlite' => 'pdo_sqlite',
        'sqlite3' => 'pdo_sqlite',
        'pgsql' => 'pdo_pgsql',
        'postgres' => 'pdo_pgsql',
        'postgresql' => 'pdo_pgsql',
        'mysql' => 'pdo_mysql',
        'mariadb' => 'pdo_mysql',
    ];

    /** @var list<list<callable(): void>> */
    private array $afterCommitScopes = [];

    /**
     * @param ?Closure(): float $monotonicClockMs Optional monotonic millisecond clock override.
     * @throws DatabaseException
     */
    private function __construct(
        private readonly Connection $connection,
        private readonly ?LoggerChannelFactoryInterface $loggerFactory = null,
        private readonly int $slowQueryThresholdMs = self::DEFAULT_SLOW_QUERY_THRESHOLD_MS,
        private readonly ?Closure $monotonicClockMs = null,
    ) {
        self::assertValidSlowQueryThreshold($this->slowQueryThresholdMs);
    }

    /**
     * Creates a connection from a DSN string (e.g. "sqlite::memory:", "pgsql://...", "mysql://...").
     *
     * @param array<int|string, mixed> $driverOptions
     * @throws DatabaseException
     */
    public static function fromDsn(
        #[SensitiveParameter]
        string $dsn,
        array $driverOptions = [],
        ?LoggerChannelFactoryInterface $loggerFactory = null,
        int $slowQueryThresholdMs = self::DEFAULT_SLOW_QUERY_THRESHOLD_MS,
    ): self {
        self::assertValidSlowQueryThreshold($slowQueryThresholdMs);

        $startedAtMs = self::monotonicNowMs();

        if (trim($dsn) === '') {
            $exception = new DatabaseException('Database DSN cannot be empty.');
            self::emitError(
                $loggerFactory,
                'Database connection failed.',
                $exception,
                self::elapsedMs($startedAtMs, self::monotonicNowMs()),
            );

            throw $exception;
        }

        try {
            $params = (new DsnParser(self::SCHEME_MAPPING))->parse($dsn);

            if ($driverOptions !== []) {
                $params['driverOptions'] = $driverOptions;
            }

            $configuration = null;
            $driver = $params['driver'] ?? null;
            if ($driver === 'pdo_sqlite') {
                $configuration = new Configuration();
                $configuration->setMiddlewares([self::sqliteForeignKeysMiddleware()]);
            }

            return new self(
                DriverManager::getConnection($params, $configuration),
                $loggerFactory,
                $slowQueryThresholdMs,
            );
        } catch (DbalException $e) {
            $exception = self::translateDatabaseException($e);
            self::emitError(
                $loggerFactory,
                'Database connection failed.',
                $exception,
                self::elapsedMs($startedAtMs, self::monotonicNowMs()),
            );

            throw $exception;
        }
    }

    /**
     * Wraps an existing Doctrine DBAL connection behind the vendor-neutral ConnectionInterface.
     *
     * @param ?Closure(): float $monotonicClockMs Optional monotonic millisecond clock override.
     * @throws DatabaseException
     */
    public static function fromDbal(
        Connection $connection,
        ?LoggerChannelFactoryInterface $loggerFactory = null,
        int $slowQueryThresholdMs = self::DEFAULT_SLOW_QUERY_THRESHOLD_MS,
        ?Closure $monotonicClockMs = null,
    ): self {
        return new self($connection, $loggerFactory, $slowQueryThresholdMs, $monotonicClockMs);
    }

    /**
     * @throws DatabaseException
     */
    public function driverName(): string
    {
        $startedAtMs = $this->nowMs();

        try {
            $platform = $this->connection->getDatabasePlatform();
        } catch (DbalException $e) {
            $exception = self::translateDatabaseException($e);
            self::emitError(
                $this->loggerFactory,
                'Database connection failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            throw $exception;
        }

        return match (true) {
            $platform instanceof SQLitePlatform => 'sqlite',
            $platform instanceof PostgreSQLPlatform => 'pgsql',
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            default => strtolower(str_replace('Platform', '', (new ReflectionClass($platform))->getShortName())),
        };
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     * @throws QueryException
     */
    public function select(string $sql, #[SensitiveParameter] array $params = []): array
    {
        [$normalizedParams, $types] = self::normalizeParams($params);
        $startedAtMs = $this->nowMs();

        try {
            $rows = $this->connection->fetchAllAssociative($sql, $normalizedParams, $types);
        } catch (DbalException $e) {
            $exception = self::translateQueryException($e);
            self::emitError(
                $this->loggerFactory,
                'Database query execution failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
                $sql,
            );

            throw $exception;
        }

        $this->logSlowQueryIfNeeded($sql, self::elapsedMs($startedAtMs, $this->nowMs()));

        return $rows;
    }

    /**
     * @param array<int|string, mixed> $params
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function execute(string $sql, #[SensitiveParameter] array $params = []): int
    {
        [$normalizedParams, $types] = self::normalizeParams($params);
        $startedAtMs = $this->nowMs();

        try {
            $affected = (int) $this->connection->executeStatement($sql, $normalizedParams, $types);
        } catch (DbalUniqueConstraintViolationException $e) {
            $exception = self::translateUniqueConstraintViolationException($e);
            self::emitError(
                $this->loggerFactory,
                'Database query execution failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
                $sql,
            );

            throw $exception;
        } catch (DbalException $e) {
            $exception = self::translateQueryException($e);
            self::emitError(
                $this->loggerFactory,
                'Database query execution failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
                $sql,
            );

            throw $exception;
        }

        $this->logSlowQueryIfNeeded($sql, self::elapsedMs($startedAtMs, $this->nowMs()));

        return $affected;
    }

    /**
     * @throws DatabaseException
     */
    public function lastInsertId(?string $name = null): string
    {
        $startedAtMs = $this->nowMs();

        try {
            if ($name !== null && $name !== '' && $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                $value = $this->connection->fetchOne('SELECT CURRVAL(?)', [$name], [ParameterType::STRING]);

                if (!is_int($value) && !is_string($value)) {
                    throw new DatabaseException(sprintf('Unable to resolve sequence value for "%s".', $name));
                }

                return (string) $value;
            }

            return (string) $this->connection->lastInsertId();
        } catch (DbalException $e) {
            $exception = self::translateDatabaseException($e);
            self::emitError(
                $this->loggerFactory,
                'Database lastInsertId lookup failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            throw $exception;
        }
    }

    /**
     * @throws TransactionException
     */
    public function beginTransaction(): void
    {
        $startedAtMs = $this->nowMs();

        try {
            $this->connection->beginTransaction();
        } catch (DbalException $e) {
            $exception = self::translateTransactionException($e);
            self::emitError(
                $this->loggerFactory,
                'Database transaction begin failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            throw $exception;
        }

        $this->afterCommitScopes[] = [];
        $nestingLevel = $this->connection->getTransactionNestingLevel();
        for ($i = count($this->afterCommitScopes); $i < $nestingLevel; $i++) {
            $this->afterCommitScopes[] = [];
        }
    }

    /**
     * @throws TransactionException
     */
    public function commit(): void
    {
        $startedAtMs = $this->nowMs();

        try {
            $this->connection->commit();
        } catch (DbalException $e) {
            $this->trimScopesToNestingLevel();

            $exception = self::translateTransactionException($e);
            self::emitError(
                $this->loggerFactory,
                'Database transaction commit failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            throw $exception;
        }

        $committed = array_pop($this->afterCommitScopes);
        if ($committed !== null) {
            $parentIndex = array_key_last($this->afterCommitScopes);
            if ($parentIndex !== null) {
                foreach ($committed as $callback) {
                    $this->afterCommitScopes[$parentIndex][] = $callback;
                }
            } else {
                foreach ($committed as $callback) {
                    $callback();
                }
            }
        }
    }

    /**
     * @throws TransactionException
     */
    public function rollback(): void
    {
        $startedAtMs = $this->nowMs();

        try {
            $this->connection->rollBack();
        } catch (DbalException $e) {
            $this->trimScopesToNestingLevel();

            $exception = self::translateTransactionException($e);
            self::emitError(
                $this->loggerFactory,
                'Database transaction rollback failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            throw $exception;
        }

        array_pop($this->afterCommitScopes);
    }

    public function inTransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }

    /**
     * @template T
     * @param callable(self): T $callback
     * @return T
     * @throws Throwable
     */
    public function transactional(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (Throwable $e) {
            if ($this->inTransaction()) {
                try {
                    $this->rollback();
                } catch (TransactionException) {
                    // Preserve the original failure that triggered the rollback.
                }
            }

            if ($e instanceof DbalUniqueConstraintViolationException) {
                throw self::translateUniqueConstraintViolationException($e);
            }

            if ($e instanceof DbalException) {
                throw self::translateDatabaseException($e);
            }

            throw $e;
        }
    }

    /**
     * @param callable(): void $callback
     */
    public function afterCommit(callable $callback): void
    {
        if (!$this->inTransaction()) {
            $callback();
        } else {
            if ($this->afterCommitScopes === []) {
                $scopeCount = max(1, $this->connection->getTransactionNestingLevel());
                for ($i = 0; $i < $scopeCount; $i++) {
                    $this->afterCommitScopes[] = [];
                }
            }

            $topIndex = array_key_last($this->afterCommitScopes);
            if ($topIndex !== null) {
                $this->afterCommitScopes[$topIndex][] = $callback;
            }
        }
    }

    public function query(): QueryBuilderInterface
    {
        return new DbalQueryBuilder(
            $this,
            $this->connection,
            fn(): AbstractPlatform => $this->resolveQueryPlatform(),
        );
    }

    public function schema(): SchemaBuilderInterface
    {
        return new DbalSchemaBuilder(
            $this->connection,
            fn(): Closure => $this->startSchemaFailureTracker(),
        );
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{list<mixed>, list<ParameterType>}|array{array<string, mixed>, array<string, ParameterType>}
     * @throws QueryException
     */
    private static function normalizeParams(#[SensitiveParameter] array $params): array
    {
        if ($params === []) {
            return [[], []];
        }

        $hasIntKeys = false;
        $hasStringKeys = false;

        foreach ($params as $key => $_value) {
            if (is_int($key)) {
                $hasIntKeys = true;
            } else {
                $hasStringKeys = true;
            }
        }

        if ($hasIntKeys && $hasStringKeys) {
            throw new QueryException('Query parameters cannot mix positional and named keys.');
        }

        if ($hasIntKeys) {
            if (!array_is_list($params)) {
                throw new QueryException('Positional query parameters must use sequential zero-based integer keys.');
            }

            $types = [];
            foreach ($params as $value) {
                $types[] = self::inferParameterType($value);
            }

            return [$params, $types];
        }

        /** @var array<string, mixed> $namedParams */
        $namedParams = [];
        /** @var array<string, ParameterType> $types */
        $types = [];

        foreach ($params as $key => $value) {
            $name = (string) $key;
            $namedParams[$name] = $value;
            $types[$name] = self::inferParameterType($value);
        }

        return [$namedParams, $types];
    }

    /**
     * @throws QueryException
     */
    private static function inferParameterType(#[SensitiveParameter] mixed $value): ParameterType
    {
        return match (true) {
            $value === null => ParameterType::NULL,
            is_bool($value) => ParameterType::BOOLEAN,
            is_int($value) => ParameterType::INTEGER,
            is_string($value), is_float($value) => ParameterType::STRING,
            default => throw new QueryException(sprintf(
                'Unsupported query parameter type "%s"; expected scalar or null.',
                get_debug_type($value),
            )),
        };
    }

    private function nowMs(): float
    {
        return $this->monotonicClockMs !== null
            ? ($this->monotonicClockMs)()
            : self::monotonicNowMs();
    }

    private static function monotonicNowMs(): float
    {
        return hrtime(true) / 1_000_000.0;
    }

    private static function elapsedMs(float $startedAtMs, float $endedAtMs): float
    {
        return round(max(0.0, $endedAtMs - $startedAtMs), 3);
    }

    private function logSlowQueryIfNeeded(string $sql, float $durationMs): void
    {
        if ($this->slowQueryThresholdMs > 0 && $durationMs >= $this->slowQueryThresholdMs) {
            $this->loggerFactory?->channel(self::LOG_CHANNEL)->warning('Slow database query detected.', [
                'sql' => $sql,
                'duration_ms' => $durationMs,
                'threshold_ms' => $this->slowQueryThresholdMs,
            ]);
        }
    }

    private static function emitError(
        ?LoggerChannelFactoryInterface $loggerFactory,
        string $message,
        DatabaseException $exception,
        float $durationMs,
        ?string $sql = null,
    ): void {
        $context = [
            'exception' => $exception,
            'duration_ms' => $durationMs,
        ];

        if ($sql !== null) {
            $context['sql'] = $sql;
        }

        $loggerFactory?->channel(self::LOG_CHANNEL)->error($message, $context);
    }

    /**
     * @throws DatabaseException
     */
    private static function assertValidSlowQueryThreshold(int $slowQueryThresholdMs): void
    {
        if ($slowQueryThresholdMs < 0) {
            throw new DatabaseException(sprintf(
                'Slow query threshold must be a non-negative integer (milliseconds), got %d.',
                $slowQueryThresholdMs,
            ));
        }
    }

    /**
     * @throws QueryException
     */
    private function resolveQueryPlatform(): AbstractPlatform
    {
        $startedAtMs = $this->nowMs();

        try {
            return $this->connection->getDatabasePlatform();
        } catch (DbalException $e) {
            $exception = self::translateQueryException($e);
            self::emitError(
                $this->loggerFactory,
                'Database connection failed.',
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            throw $exception;
        }
    }

    /**
     * @return Closure(string, DbalException): SchemaException
     */
    private function startSchemaFailureTracker(): Closure
    {
        $startedAtMs = $this->nowMs();

        return function (string $message, DbalException $e) use ($startedAtMs): SchemaException {
            $exception = self::translateSchemaException($e);
            self::emitError(
                $this->loggerFactory,
                $message,
                $exception,
                self::elapsedMs($startedAtMs, $this->nowMs()),
            );

            return $exception;
        };
    }

    private static function translateDatabaseException(DbalException $e): DatabaseException
    {
        return new DatabaseException(DbalCredentialRedactor::redact($e->getMessage()), (int) $e->getCode());
    }

    private static function translateQueryException(DbalException $e): QueryException
    {
        return new QueryException(DbalCredentialRedactor::redact($e->getMessage()), (int) $e->getCode());
    }

    private static function translateSchemaException(DbalException $e): SchemaException
    {
        return new SchemaException(DbalCredentialRedactor::redact($e->getMessage()), (int) $e->getCode());
    }

    private static function translateUniqueConstraintViolationException(
        DbalUniqueConstraintViolationException $e,
    ): UniqueConstraintViolationException {
        return new UniqueConstraintViolationException(DbalCredentialRedactor::redact($e->getMessage()), (int) $e->getCode());
    }

    private static function translateTransactionException(DbalException $e): TransactionException
    {
        return new TransactionException(DbalCredentialRedactor::redact($e->getMessage()), (int) $e->getCode());
    }

    private function trimScopesToNestingLevel(): void
    {
        $excess = count($this->afterCommitScopes) - $this->connection->getTransactionNestingLevel();
        for ($i = 0; $i < $excess; $i++) {
            array_pop($this->afterCommitScopes);
        }
    }

    private static function sqliteForeignKeysMiddleware(): Middleware
    {
        return new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver) extends AbstractDriverMiddleware {
                    /**
                     * {@inheritDoc}
                     */
                    public function connect(#[SensitiveParameter] array $params): DriverConnection
                    {
                        $connection = parent::connect($params);
                        $connection->exec('PRAGMA foreign_keys = ON');

                        return $connection;
                    }
                };
            }
        };
    }
}
