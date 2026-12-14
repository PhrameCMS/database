<?php

declare(strict_types=1);

namespace PhrameCms\Database;

use Closure;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\MigrationTrackerInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Idempotency\DatabaseIdempotencyStore;
use PhrameCms\Database\Idempotency\IdempotencySchemaInstaller;
use PhrameCms\Database\Migration\MigrationTracker;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use SensitiveParameter;

final class DatabaseModule implements ModuleInterface
{
    public const string NAME = 'phrame.database';

    /** @var Closure(ContainerInterface): ConnectionInterface */
    private readonly Closure $connectionFactory;

    /**
     * @param ConnectionInterface|callable(ContainerInterface): ConnectionInterface|string $connection
     *     A configured connection instance, a lazy factory callable, or a DSN string
     *     ("memory", "memory://", "sqlite::memory:", "pgsql://...", "mysql://...").
     * @param array<int|string, mixed> $driverOptions Driver options passed to DbalConnection::fromDsn() when $connection is a DSN string.
     * @param ?LoggerChannelFactoryInterface $loggerFactory Optional logger channel factory override (when null, resolved lazily from the container).
     * @param int $slowQueryThresholdMs Slow query warning threshold in milliseconds (0 disables slow-query logging).
     * @param string $idempotencyTable Table name for persistent operation idempotency records.
     * @param int $idempotencyTtlSeconds Positive TTL in seconds for stored idempotency records.
     * @throws DatabaseException
     */
    public function __construct(
        #[SensitiveParameter]
        ConnectionInterface|callable|string $connection,
        private readonly string $migrationsTable = MigrationTracker::DEFAULT_TABLE,
        array $driverOptions = [],
        ?LoggerChannelFactoryInterface $loggerFactory = null,
        int $slowQueryThresholdMs = DbalConnection::DEFAULT_SLOW_QUERY_THRESHOLD_MS,
        private readonly string $idempotencyTable = IdempotencySchemaInstaller::DEFAULT_TABLE,
        private readonly int $idempotencyTtlSeconds = DatabaseIdempotencyStore::DEFAULT_TTL_SECONDS,
    ) {
        IdentifierValidator::assertValid($this->migrationsTable, 'table');
        IdentifierValidator::assertValid($this->idempotencyTable, 'table');

        if ($slowQueryThresholdMs < 0) {
            throw new DatabaseException(sprintf(
                'Slow query threshold must be a non-negative integer (milliseconds), got %d.',
                $slowQueryThresholdMs,
            ));
        }

        if ($this->idempotencyTtlSeconds < 1) {
            throw new DatabaseException(sprintf(
                'Idempotency TTL must be a positive integer (seconds), got %d.',
                $this->idempotencyTtlSeconds,
            ));
        }

        if ($connection instanceof ConnectionInterface) {
            $this->connectionFactory = static fn(): ConnectionInterface => $connection;
        } elseif (is_string($connection)) {
            $dsn = trim($connection);
            if ($dsn === '') {
                throw new DatabaseException('Database DSN cannot be empty.');
            }

            $this->connectionFactory = static function (ContainerInterface $container) use (
                $dsn,
                $driverOptions,
                $loggerFactory,
                $slowQueryThresholdMs,
            ): ConnectionInterface {
                if ($dsn === 'memory' || $dsn === 'memory://') {
                    return new InMemoryConnection();
                }

                $resolvedLoggerFactory = $loggerFactory ?? self::resolveLoggerFactory($container);

                return DbalConnection::fromDsn(
                    $dsn,
                    $driverOptions,
                    $resolvedLoggerFactory,
                    $slowQueryThresholdMs,
                );
            };
        } else {
            $factory = Closure::fromCallable($connection);
            $this->connectionFactory = static function (ContainerInterface $container) use ($factory): ConnectionInterface {
                $resolved = $factory($container);

                if (!$resolved instanceof ConnectionInterface) {
                    throw new DatabaseException(sprintf(
                        'Database connection factory must return an instance of %s, got %s.',
                        ConnectionInterface::class,
                        get_debug_type($resolved),
                    ));
                }

                return $resolved;
            };
        }
    }

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(ConnectionInterface::class, $this->connectionFactory);

        $migrationsTable = $this->migrationsTable;
        $builder->singleton(
            MigrationTracker::class,
            static fn(ContainerInterface $container): MigrationTracker => new MigrationTracker(
                self::resolveConnection($container),
                null,
                $migrationsTable,
                self::resolveClock($container),
            ),
        );
        $builder->alias(MigrationTrackerInterface::class, MigrationTracker::class);

        $idempotencyTable = $this->idempotencyTable;
        $builder->singleton(
            IdempotencySchemaInstaller::class,
            static fn(ContainerInterface $container): IdempotencySchemaInstaller => new IdempotencySchemaInstaller(
                connection: self::resolveConnection($container),
                tableName: $idempotencyTable,
            ),
            [SchemaInstallerInterface::SERVICE_TAG],
        );

        $idempotencyTtlSeconds = $this->idempotencyTtlSeconds;
        $builder->singleton(
            DatabaseIdempotencyStore::class,
            static fn(ContainerInterface $container): DatabaseIdempotencyStore => new DatabaseIdempotencyStore(
                connection: self::resolveConnection($container),
                clock: self::resolveClock($container),
                ttlSeconds: $idempotencyTtlSeconds,
                tableName: $idempotencyTable,
            ),
        );
        $builder->alias(IdempotencyStoreInterface::class, DatabaseIdempotencyStore::class);

        $builder->singleton(
            SchemaInstallRunner::class,
            static function (ContainerInterface $container): SchemaInstallRunner {
                if (!$container instanceof TaggedContainerInterface) {
                    throw new DatabaseException(sprintf(
                        'Container must implement %s to discover services tagged "%s".',
                        TaggedContainerInterface::class,
                        SchemaInstallerInterface::SERVICE_TAG,
                    ));
                }

                $installers = [];

                foreach ($container->tagged(SchemaInstallerInterface::SERVICE_TAG) as $service) {
                    if (!$service instanceof SchemaInstallerInterface) {
                        throw new DatabaseException(sprintf(
                            'Service tagged "%s" must implement %s, got %s.',
                            SchemaInstallerInterface::SERVICE_TAG,
                            SchemaInstallerInterface::class,
                            get_debug_type($service),
                        ));
                    }

                    $installers[] = $service;
                }

                return new SchemaInstallRunner($installers);
            },
        );
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @throws DatabaseException
     */
    private static function resolveConnection(ContainerInterface $container): ConnectionInterface
    {
        $connection = $container->get(ConnectionInterface::class);

        if (!$connection instanceof ConnectionInterface) {
            throw new DatabaseException(sprintf(
                'Service "%s" must implement %s, got %s.',
                ConnectionInterface::class,
                ConnectionInterface::class,
                get_debug_type($connection),
            ));
        }

        return $connection;
    }

    /**
     * @throws DatabaseException
     */
    private static function resolveClock(ContainerInterface $container): ?ClockInterface
    {
        if (!$container->has(ClockInterface::class)) {
            return null;
        }

        $resolvedClock = $container->get(ClockInterface::class);
        if (!$resolvedClock instanceof ClockInterface) {
            throw new DatabaseException(sprintf(
                'Service "%s" must implement %s, got %s.',
                ClockInterface::class,
                ClockInterface::class,
                get_debug_type($resolvedClock),
            ));
        }

        return $resolvedClock;
    }

    /**
     * @throws DatabaseException
     */
    private static function resolveLoggerFactory(ContainerInterface $container): ?LoggerChannelFactoryInterface
    {
        if (!$container->has(LoggerChannelFactoryInterface::class)) {
            return null;
        }

        $resolved = $container->get(LoggerChannelFactoryInterface::class);
        if (!$resolved instanceof LoggerChannelFactoryInterface) {
            throw new DatabaseException(sprintf(
                'Service "%s" must implement %s, got %s.',
                LoggerChannelFactoryInterface::class,
                LoggerChannelFactoryInterface::class,
                get_debug_type($resolved),
            ));
        }

        return $resolved;
    }
}
