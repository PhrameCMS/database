<?php

declare(strict_types=1);

namespace Phrame\Database;

use Closure;
use Phrame\Core\Contract\ContainerBuilderInterface;
use Phrame\Core\Contract\ModuleInterface;
use Phrame\Database\Contract\ConnectionInterface;
use Phrame\Database\Contract\MigrationTrackerInterface;
use Phrame\Database\Driver\DbalConnection;
use Phrame\Database\Driver\InMemoryConnection;
use Phrame\Database\Exception\DatabaseException;
use Phrame\Database\Migration\MigrationTracker;
use Phrame\Database\Schema\IdentifierValidator;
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
     * @throws DatabaseException
     */
    public function __construct(
        #[SensitiveParameter]
        ConnectionInterface|callable|string $connection,
        private readonly string $migrationsTable = MigrationTracker::DEFAULT_TABLE,
        array $driverOptions = [],
    ) {
        IdentifierValidator::assertValid($this->migrationsTable, 'table');

        if ($connection instanceof ConnectionInterface) {
            $this->connectionFactory = static fn(): ConnectionInterface => $connection;
        } elseif (is_string($connection)) {
            $dsn = trim($connection);
            if ($dsn === '') {
                throw new DatabaseException('Database DSN cannot be empty.');
            }

            $this->connectionFactory = static fn(): ConnectionInterface => ($dsn === 'memory' || $dsn === 'memory://')
                ? new InMemoryConnection()
                : DbalConnection::fromDsn($dsn, $driverOptions);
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
            static function (ContainerInterface $container) use ($migrationsTable): MigrationTracker {
                $connection = $container->get(ConnectionInterface::class);

                if (!$connection instanceof ConnectionInterface) {
                    throw new DatabaseException(sprintf(
                        'Service "%s" must implement %s, got %s.',
                        ConnectionInterface::class,
                        ConnectionInterface::class,
                        get_debug_type($connection),
                    ));
                }

                return new MigrationTracker($connection, null, $migrationsTable);
            },
        );
        $builder->alias(MigrationTrackerInterface::class, MigrationTracker::class);
    }

    public function boot(ContainerInterface $container): void {}
}
