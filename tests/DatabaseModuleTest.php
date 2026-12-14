<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\MigrationTrackerInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Idempotency\DatabaseIdempotencyStore;
use PhrameCms\Database\Idempotency\IdempotencySchemaInstaller;
use PhrameCms\Database\Migration\MigrationTracker;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use stdClass;
use Stringable;

final class DatabaseModuleTest extends TestCase
{
    public function testModuleMetadataAndBootsCleanlyInsideKernelWithConfiguredConnection(): void
    {
        $connection = new InMemoryConnection();
        $module = new DatabaseModule($connection);

        self::assertSame('phrame.database', $module->name());
        self::assertSame([], $module->dependencies());

        $kernel = new Kernel([$module]);
        $kernel->boot();

        self::assertTrue($kernel->isBooted());

        $container = $kernel->container();
        self::assertTrue($container->has(ConnectionInterface::class));
        self::assertTrue($container->has(MigrationTrackerInterface::class));
        self::assertTrue($container->has(MigrationTracker::class));

        $resolvedConnection = $container->get(ConnectionInterface::class);
        self::assertSame($connection, $resolvedConnection);
        self::assertSame($connection, $container->get(ConnectionInterface::class));

        $tracker = $container->get(MigrationTrackerInterface::class);
        self::assertInstanceOf(MigrationTracker::class, $tracker);
        self::assertSame($tracker, $container->get(MigrationTrackerInterface::class));
        self::assertSame($tracker, $container->get(MigrationTracker::class));

        $tracker->markRun('phrame.database', '0001_init');
        self::assertTrue($tracker->hasRun('phrame.database', '0001_init'));
        self::assertSame(['0001_init'], $tracker->appliedVersions('phrame.database'));
    }

    public function testModuleSupportsLazyFactoryAndDownstreamDependentModuleInKernel(): void
    {
        $factoryInvocations = 0;

        $databaseModule = new DatabaseModule(
            static function (ContainerInterface $container) use (&$factoryInvocations): ConnectionInterface {
                self::assertTrue($container->has(Kernel::class));
                $factoryInvocations++;

                return new InMemoryConnection();
            },
            migrationsTable: 'custom_migrations',
        );

        $downstreamModule = new class implements ModuleInterface {
            public bool $booted = false;

            public function name(): string
            {
                return 'phrame.sample';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void {}

            public function boot(ContainerInterface $container): void
            {
                $connection = $container->get(ConnectionInterface::class);
                assert($connection instanceof ConnectionInterface);

                $tracker = $container->get(MigrationTrackerInterface::class);
                assert($tracker instanceof MigrationTrackerInterface);

                if (!$tracker->hasRun('phrame.sample', '0001_items')) {
                    $connection->schema()->createTable('sample_items', static function (TableBlueprint $table): void {
                        $table->column('id', ColumnType::Integer, autoIncrement: true);
                        $table->column('title', ColumnType::String, length: 64);
                        $table->primaryKey('id');
                    });
                    $tracker->markRun('phrame.sample', '0001_items');
                }

                $this->booted = true;
            }
        };

        // Pass downstream module first to verify topological resolution boots phrame.database first
        $kernel = new Kernel([$downstreamModule, $databaseModule]);
        self::assertSame(0, $factoryInvocations);

        $kernel->boot();

        self::assertTrue($downstreamModule->booted);
        self::assertSame(1, $factoryInvocations);

        $resolvedModules = array_map(static fn(ModuleInterface $m): string => $m->name(), $kernel->modules());
        self::assertSame(['phrame.database', 'phrame.sample'], $resolvedModules);

        $connection = $kernel->container()->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        self::assertTrue($connection->schema()->hasTable('custom_migrations'));
        self::assertTrue($connection->schema()->hasTable('sample_items'));

        $tracker = $kernel->container()->get(MigrationTrackerInterface::class);
        self::assertInstanceOf(MigrationTrackerInterface::class, $tracker);
        self::assertSame(['0001_items'], $tracker->appliedVersions('phrame.sample'));
    }

    public function testModuleSupportsMemoryAndDbalDsnStringsLazily(): void
    {
        foreach (['memory', 'memory://', '  memory  '] as $memoryDsn) {
            $kernel = new Kernel([new DatabaseModule($memoryDsn)]);
            $kernel->boot();

            $connection = $kernel->container()->get(ConnectionInterface::class);
            self::assertInstanceOf(InMemoryConnection::class, $connection);
            self::assertSame('memory', $connection->driverName());
        }

        $sqliteKernel = new Kernel([new DatabaseModule('sqlite::memory:', driverOptions: [\PDO::ATTR_TIMEOUT => 5])]);
        $sqliteKernel->boot();

        $dbalConnection = $sqliteKernel->container()->get(ConnectionInterface::class);
        self::assertInstanceOf(DbalConnection::class, $dbalConnection);
    }

    public function testModuleValidatesEmptyDsnInvalidMigrationsTableAndInvalidFactoryReturn(): void
    {
        try {
            new DatabaseModule('   ');
            self::fail('Expected DatabaseException for empty DSN.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('Database DSN cannot be empty', $e->getMessage());
        }

        try {
            new DatabaseModule(new InMemoryConnection(), migrationsTable: 'bad;table');
            self::fail('Expected SchemaException for invalid migrations table name.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        /** @phpstan-ignore argument.type */
        $badFactoryModule = new DatabaseModule(static fn(): object => new stdClass());
        $kernel = new Kernel([$badFactoryModule]);
        $kernel->boot();

        try {
            $kernel->container()->get(ConnectionInterface::class);
            self::fail('Expected ContainerException wrapping DatabaseException for invalid factory return.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(DatabaseException::class, $e->getPrevious());
            self::assertStringContainsString('must return an instance of', $e->getPrevious()->getMessage());
        }
    }

    public function testMigrationTrackerFactoryRejectsOverriddenNonConnectionService(): void
    {
        $overrideModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.override';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(ConnectionInterface::class, static fn(): object => new stdClass());
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new DatabaseModule(new InMemoryConnection()), $overrideModule]);
        $kernel->boot();

        try {
            $kernel->container()->get(MigrationTrackerInterface::class);
            self::fail('Expected ContainerException wrapping DatabaseException when ConnectionInterface is overridden.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(DatabaseException::class, $e->getPrevious());
            self::assertStringContainsString('must implement', $e->getPrevious()->getMessage());
        }
    }

    public function testSchemaInstallRunnerDiscoversTaggedInstallersInPriorityOrder(): void
    {
        $executionOrder = [];

        $makeInstaller = static function (
            SchemaBuilderInterface $schema,
            string $name,
            array $tables,
        ) use (&$executionOrder): SchemaInstallerInterface {
            /** @var list<string> $tables */
            return new class ($schema, $name, $tables, $executionOrder) implements SchemaInstallerInterface {
                /**
                 * @param list<string> $tables
                 * @param list<string> $executionOrder
                 */
                public function __construct(
                    private readonly SchemaBuilderInterface $schema,
                    private readonly string $name,
                    private readonly array $tables,
                    public array &$executionOrder,
                ) {}

                public function name(): string
                {
                    return $this->name;
                }

                /**
                 * @return list<string>
                 */
                public function tables(): array
                {
                    return $this->tables;
                }

                public function isInstalled(): bool
                {
                    foreach ($this->tables as $table) {
                        if (!$this->schema->hasTable($table)) {
                            return false;
                        }
                    }

                    return true;
                }

                public function install(): void
                {
                    $this->executionOrder[] = $this->name;

                    foreach ($this->tables as $tableName) {
                        if (!$this->schema->hasTable($tableName)) {
                            $this->schema->createTable($tableName, static function (TableBlueprint $table): void {
                                $table->column('id', ColumnType::Integer, autoIncrement: true);
                                $table->primaryKey('id');
                            });
                        }
                    }
                }
            };
        };

        $customModule = new class ($makeInstaller) implements ModuleInterface {
            /**
             * @param \Closure(SchemaBuilderInterface, string, list<string>): SchemaInstallerInterface $makeInstaller
             */
            public function __construct(
                private readonly \Closure $makeInstaller,
            ) {}

            public function name(): string
            {
                return 'acme.shop';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $makeInstaller = $this->makeInstaller;

                $builder->singleton(
                    'installer.low',
                    static function (ContainerInterface $container) use ($makeInstaller): SchemaInstallerInterface {
                        $connection = $container->get(ConnectionInterface::class);
                        assert($connection instanceof ConnectionInterface);

                        return $makeInstaller($connection->schema(), 'acme.low', ['low_table']);
                    },
                );
                $builder->tag('installer.low', SchemaInstallerInterface::SERVICE_TAG, priority: 10);

                $builder->singleton(
                    'installer.high',
                    static function (ContainerInterface $container) use ($makeInstaller): SchemaInstallerInterface {
                        $connection = $container->get(ConnectionInterface::class);
                        assert($connection instanceof ConnectionInterface);

                        return $makeInstaller($connection->schema(), 'acme.high', ['high_table']);
                    },
                );
                $builder->tag('installer.high', SchemaInstallerInterface::SERVICE_TAG, priority: 100);

                $builder->singleton(
                    'installer.default',
                    static function (ContainerInterface $container) use ($makeInstaller): SchemaInstallerInterface {
                        $connection = $container->get(ConnectionInterface::class);
                        assert($connection instanceof ConnectionInterface);

                        return $makeInstaller($connection->schema(), 'acme.default', ['default_table']);
                    },
                    [SchemaInstallerInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $connection = new InMemoryConnection();
        $kernel = new Kernel([new DatabaseModule($connection), $customModule]);
        $kernel->boot();

        $container = $kernel->container();
        self::assertTrue($container->has(SchemaInstallRunner::class));

        $runner = $container->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);
        self::assertSame($runner, $container->get(SchemaInstallRunner::class));

        $report = $runner->installAll();

        self::assertSame(['acme.high', 'acme.low', 'acme.default'], $executionOrder);
        self::assertSame(
            ['acme.high', 'acme.low', IdempotencySchemaInstaller::INSTALLER_NAME, 'acme.default'],
            $report->installers,
        );
        self::assertSame(
            ['high_table', 'low_table', IdempotencySchemaInstaller::DEFAULT_TABLE, 'default_table'],
            $report->tables,
        );
        self::assertTrue($connection->schema()->hasTable('high_table'));
        self::assertTrue($connection->schema()->hasTable('low_table'));
        self::assertTrue($connection->schema()->hasTable(IdempotencySchemaInstaller::DEFAULT_TABLE));
        self::assertTrue($connection->schema()->hasTable('default_table'));
    }

    public function testSchemaInstallRunnerRejectsMisTaggedServiceWithDatabaseException(): void
    {
        $badTagModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_tag';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'not.an.installer',
                    static fn(): object => new stdClass(),
                    [SchemaInstallerInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new DatabaseModule(new InMemoryConnection()), $badTagModule]);
        $kernel->boot();

        try {
            $kernel->container()->get(SchemaInstallRunner::class);
            self::fail('Expected ContainerException wrapping DatabaseException for mis-tagged service.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(DatabaseException::class, $e->getPrevious());
            self::assertStringContainsString(SchemaInstallerInterface::SERVICE_TAG, $e->getPrevious()->getMessage());
            self::assertStringContainsString(SchemaInstallerInterface::class, $e->getPrevious()->getMessage());
            self::assertStringContainsString('stdClass', $e->getPrevious()->getMessage());
        }
    }

    public function testSchemaInstallRunnerRejectsNonTaggedContainerWithDatabaseException(): void
    {
        $builder = new class implements ContainerBuilderInterface {
            public mixed $capturedFactory = null;

            public function singleton(string $id, callable|string $factory, array $tags = [], int $priority = 0): void
            {
                if ($id === SchemaInstallRunner::class) {
                    $this->capturedFactory = $factory;
                }
            }

            public function factory(string $id, callable|string $factory, array $tags = [], int $priority = 0): void {}

            public function alias(string $alias, string $target, int $priority = 0): void {}

            public function tag(string $id, string $tag, int $priority = 0): void {}

            public function untag(string $id, string $tag): void {}

            /**
             * @param class-string $class
             * @param list<string> $tags
             */
            public function autowire(string $class, array $tags = [], bool $shared = true, int $priority = 0): void {}

            public function decorate(string $id, callable $decorator, int $priority = 0): void {}

            public function has(string $id): bool
            {
                return false;
            }
        };

        $module = new DatabaseModule(new InMemoryConnection());
        $module->register($builder);

        $capturedFactory = $builder->capturedFactory;
        self::assertIsCallable($capturedFactory);

        $plainContainer = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return null;
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        try {
            $capturedFactory($plainContainer);
            self::fail('Expected DatabaseException when container does not implement TaggedContainerInterface.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('TaggedContainerInterface', $e->getMessage());
            self::assertStringContainsString(SchemaInstallerInterface::SERVICE_TAG, $e->getMessage());
        }
    }

    public function testMigrationTrackerUsesBoundClockInterfaceFromContainer(): void
    {
        $frozenClock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-08-20 19:45:10', new DateTimeZone('+03:00'));
            }
        };

        $clockOverrideModule = new class ($frozenClock) implements ModuleInterface {
            public function __construct(
                private readonly ClockInterface $clock,
            ) {}

            public function name(): string
            {
                return 'test.clock_override';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $clock = $this->clock;
                $builder->singleton(ClockInterface::class, static fn(): ClockInterface => $clock);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $connection = new InMemoryConnection();
        $kernel = new Kernel([new DatabaseModule($connection), $clockOverrideModule]);
        $kernel->boot();

        $tracker = $kernel->container()->get(MigrationTrackerInterface::class);
        self::assertInstanceOf(MigrationTracker::class, $tracker);
        $tracker->markRun('core', '0001_clock');

        $row = $connection->query()->table(MigrationTracker::DEFAULT_TABLE)->first();
        self::assertNotNull($row);
        self::assertSame('2026-08-20 16:45:10', $row['applied_at']);
    }

    public function testMigrationTrackerFallsBackToDefaultClockWhenContainerHasNoClockBinding(): void
    {
        $builder = new class implements ContainerBuilderInterface {
            public mixed $trackerFactory = null;

            public function singleton(string $id, callable|string $factory, array $tags = [], int $priority = 0): void
            {
                if ($id === MigrationTracker::class) {
                    $this->trackerFactory = $factory;
                }
            }

            public function factory(string $id, callable|string $factory, array $tags = [], int $priority = 0): void {}

            public function alias(string $alias, string $target, int $priority = 0): void {}

            public function tag(string $id, string $tag, int $priority = 0): void {}

            public function untag(string $id, string $tag): void {}

            /**
             * @param class-string $class
             * @param list<string> $tags
             */
            public function autowire(string $class, array $tags = [], bool $shared = true, int $priority = 0): void {}

            public function decorate(string $id, callable $decorator, int $priority = 0): void {}

            public function has(string $id): bool
            {
                return false;
            }
        };

        $connection = new InMemoryConnection();
        $module = new DatabaseModule($connection);
        $module->register($builder);

        $trackerFactory = $builder->trackerFactory;
        self::assertIsCallable($trackerFactory);

        $standaloneContainer = new class ($connection) implements ContainerInterface {
            public function __construct(
                private readonly ConnectionInterface $connection,
            ) {}

            public function get(string $id): mixed
            {
                if ($id === ConnectionInterface::class) {
                    return $this->connection;
                }

                throw new DatabaseException('Unexpected service lookup: ' . $id);
            }

            public function has(string $id): bool
            {
                return $id === ConnectionInterface::class;
            }
        };

        $tracker = $trackerFactory($standaloneContainer);
        self::assertInstanceOf(MigrationTracker::class, $tracker);

        $before = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $tracker->markRun('core', '0001_standalone');
        $after = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $row = $connection->query()->table(MigrationTracker::DEFAULT_TABLE)->first();
        self::assertNotNull($row);
        self::assertIsString($row['applied_at']);
        self::assertGreaterThanOrEqual($before, $row['applied_at']);
        self::assertLessThanOrEqual($after, $row['applied_at']);
    }

    public function testMigrationTrackerFactoryRejectsOverriddenNonClockService(): void
    {
        $overrideModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_clock';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(ClockInterface::class, static fn(): object => new stdClass());
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new DatabaseModule(new InMemoryConnection()), $overrideModule]);
        $kernel->boot();

        try {
            $kernel->container()->get(MigrationTrackerInterface::class);
            self::fail('Expected ContainerException wrapping DatabaseException when ClockInterface is overridden.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(DatabaseException::class, $e->getPrevious());
            self::assertStringContainsString(ClockInterface::class, $e->getPrevious()->getMessage());
            self::assertStringContainsString('must implement', $e->getPrevious()->getMessage());
        }
    }

    public function testModuleLazilyResolvesLoggerChannelFactoryFromContainerForDbalDsn(): void
    {
        $factory = new RecordingDatabaseLoggerFactory();

        $loggingOverrideModule = new class ($factory) implements ModuleInterface {
            public function __construct(
                private readonly LoggerChannelFactoryInterface $factory,
            ) {}

            public function name(): string
            {
                return 'test.logging_override';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $factory = $this->factory;
                $builder->singleton(
                    LoggerChannelFactoryInterface::class,
                    static fn(): LoggerChannelFactoryInterface => $factory,
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('sqlite::memory:', slowQueryThresholdMs: 0),
            $loggingOverrideModule,
        ]);
        $kernel->boot();

        $connection = $kernel->container()->get(ConnectionInterface::class);
        self::assertInstanceOf(DbalConnection::class, $connection);

        try {
            $connection->select('SELECT * FROM unknown_table WHERE email = ?', ['lazy@example.test']);
            self::fail('Expected QueryException.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $records = $factory->records();
        self::assertCount(1, $records);
        self::assertSame('database', $records[0]['channel']);
        self::assertSame('error', $records[0]['level']);
        self::assertSame('SELECT * FROM unknown_table WHERE email = ?', $records[0]['context']['sql']);
        self::assertStringNotContainsString('lazy@example.test', $records[0]['message']);
    }

    public function testModuleHonorsExplicitLoggerFactoryAndRejectsNegativeSlowQueryThreshold(): void
    {
        $explicitFactory = new RecordingDatabaseLoggerFactory();

        $kernel = new Kernel([
            new DatabaseModule(
                'sqlite::memory:',
                loggerFactory: $explicitFactory,
                slowQueryThresholdMs: 1000,
            ),
        ]);
        $kernel->boot();

        $connection = $kernel->container()->get(ConnectionInterface::class);
        self::assertInstanceOf(DbalConnection::class, $connection);

        try {
            $connection->select('SELECT * FROM nonexistent_explicit');
            self::fail('Expected QueryException.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $explicitRecords = $explicitFactory->records();
        self::assertCount(1, $explicitRecords);
        self::assertSame('database', $explicitRecords[0]['channel']);
        self::assertSame('error', $explicitRecords[0]['level']);

        try {
            new DatabaseModule('sqlite::memory:', slowQueryThresholdMs: -1);
            self::fail('Expected DatabaseException for negative slowQueryThresholdMs.');
        } catch (DatabaseException $e) {
            self::assertStringContainsString('-1', $e->getMessage());
        }
    }

    public function testModuleWorksWithoutLoggerFactoryBindingInStandaloneContainerAndRejectsInvalidBinding(): void
    {
        // 1. Standalone container without LoggerChannelFactoryInterface binding
        $builder = new class implements ContainerBuilderInterface {
            public mixed $connectionFactory = null;

            public function singleton(string $id, callable|string $factory, array $tags = [], int $priority = 0): void
            {
                if ($id === ConnectionInterface::class) {
                    $this->connectionFactory = $factory;
                }
            }

            public function factory(string $id, callable|string $factory, array $tags = [], int $priority = 0): void {}

            public function alias(string $alias, string $target, int $priority = 0): void {}

            public function tag(string $id, string $tag, int $priority = 0): void {}

            public function untag(string $id, string $tag): void {}

            /**
             * @param class-string $class
             * @param list<string> $tags
             */
            public function autowire(string $class, array $tags = [], bool $shared = true, int $priority = 0): void {}

            public function decorate(string $id, callable $decorator, int $priority = 0): void {}

            public function has(string $id): bool
            {
                return false;
            }
        };

        $module = new DatabaseModule('sqlite::memory:');
        $module->register($builder);

        $connectionFactory = $builder->connectionFactory;
        self::assertIsCallable($connectionFactory);

        $emptyContainer = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new DatabaseException('Unexpected lookup: ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        $connection = $connectionFactory($emptyContainer);
        self::assertInstanceOf(DbalConnection::class, $connection);

        // 2. Invalid LoggerChannelFactoryInterface binding rejected with DatabaseException
        $badLoggerModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_logger';
            }

            public function dependencies(): array
            {
                return [DatabaseModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(LoggerChannelFactoryInterface::class, static fn(): object => new stdClass());
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new DatabaseModule('sqlite::memory:'), $badLoggerModule]);
        $kernel->boot();

        try {
            $kernel->container()->get(ConnectionInterface::class);
            self::fail('Expected ContainerException wrapping DatabaseException for invalid LoggerChannelFactoryInterface.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(DatabaseException::class, $e->getPrevious());
            self::assertStringContainsString(LoggerChannelFactoryInterface::class, $e->getPrevious()->getMessage());
            self::assertStringContainsString('must implement', $e->getPrevious()->getMessage());
            self::assertStringContainsString('stdClass', $e->getPrevious()->getMessage());
        }
    }

    public function testModuleWiresIdempotencyStoreAndInstallerAndSupersedesKernelFallbackAcrossKernelBoots(): void
    {
        $connection = new InMemoryConnection();
        /** @var \ArrayObject<int, int> $executions */
        $executions = new \ArrayObject([0]);

        $createAppModule = static function () use ($executions): ModuleInterface {
            return new class ($executions) implements ModuleInterface {
                /**
                 * @param \ArrayObject<int, int> $executions
                 */
                public function __construct(
                    private readonly \ArrayObject $executions,
                ) {}

                public function name(): string
                {
                    return 'test.idempotency_app';
                }

                public function dependencies(): array
                {
                    return [DatabaseModule::NAME];
                }

                public function register(ContainerBuilderInterface $builder): void
                {
                    $builder->singleton(PolicyEnforcerInterface::class, AllowAllPolicyEnforcer::class);

                    $executions = $this->executions;
                    $builder->singleton(
                        'test.op.write',
                        static fn(): OperationInterface => new class ($executions) implements OperationInterface {
                            /**
                             * @param \ArrayObject<int, int> $executions
                             */
                            public function __construct(
                                private readonly \ArrayObject $executions,
                            ) {}

                            public function metadata(): OperationMetadata
                            {
                                return new OperationMetadata(
                                    name: 'test.write',
                                    description: 'Test write operation',
                                    inputSchema: [
                                        'type' => 'object',
                                        'required' => ['name'],
                                        'properties' => [
                                            'name' => ['type' => 'string'],
                                        ],
                                        'additionalProperties' => false,
                                    ],
                                    outputSchema: ['type' => 'object'],
                                    mutatesState: true,
                                );
                            }

                            public function execute(array $input, ExecutionContext $context): OperationResult
                            {
                                $run = ($this->executions[0] ?? 0) + 1;
                                $this->executions[0] = $run;

                                return new OperationResult(
                                    data: ['name' => $input['name'], 'run' => $run],
                                    target: 'item:1',
                                    afterHash: 'hash-after',
                                );
                            }
                        },
                        [OperationRegistry::OPERATION_TAG],
                    );
                }

                public function boot(ContainerInterface $container): void {}
            };
        };

        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'agent:1';
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }

            public function scopes(): array
            {
                return ['*'];
            }
        };

        // Kernel 1: DatabaseModule replaces Kernel's fallback InMemoryIdempotencyStore and installs schema via runner
        $kernel1 = new Kernel([
            new DatabaseModule($connection, idempotencyTable: 'custom_idem_records', idempotencyTtlSeconds: 600),
            $createAppModule(),
        ]);
        $kernel1->boot();

        $container1 = $kernel1->container();
        $store1 = $container1->get(IdempotencyStoreInterface::class);
        self::assertInstanceOf(DatabaseIdempotencyStore::class, $store1);
        self::assertSame($store1, $container1->get(DatabaseIdempotencyStore::class));
        self::assertSame('custom_idem_records', $store1->tableName());
        self::assertSame(600, $store1->ttlSeconds());

        $installer1 = $container1->get(IdempotencySchemaInstaller::class);
        self::assertInstanceOf(IdempotencySchemaInstaller::class, $installer1);
        self::assertSame('custom_idem_records', $installer1->tableName());

        $runner1 = $container1->get(SchemaInstallRunner::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner1);
        $report = $runner1->installAll();
        self::assertSame([IdempotencySchemaInstaller::INSTALLER_NAME], $report->installers);
        self::assertSame(['custom_idem_records'], $report->tables);

        $bus1 = $container1->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus1);

        $first = $bus1->execute(new OperationRequest(
            operation: 'test.write',
            input: ['name' => 'Alpha'],
            context: new ExecutionContext($actor, 'corr-1', idempotencyKey: 'cross-kernel-key'),
        ));
        self::assertSame(1, $executions[0]);
        self::assertSame(['name' => 'Alpha', 'run' => 1], $first->data);

        // Kernel 2: brand-new Kernel instance backed by the same DB replays the stored result without re-running handler
        $kernel2 = new Kernel([
            new DatabaseModule($connection, idempotencyTable: 'custom_idem_records', idempotencyTtlSeconds: 600),
            $createAppModule(),
        ]);
        $kernel2->boot();

        $bus2 = $kernel2->container()->get(OperationBus::class);
        self::assertInstanceOf(OperationBus::class, $bus2);

        $replayed = $bus2->execute(new OperationRequest(
            operation: 'test.write',
            input: ['name' => 'Alpha'],
            context: new ExecutionContext($actor, 'corr-2', idempotencyKey: 'cross-kernel-key'),
        ));
        self::assertSame(1, $executions[0]);
        self::assertSame($first->data, $replayed->data);
        self::assertSame('item:1', $replayed->target);
        self::assertSame('hash-after', $replayed->afterHash);

        // Mismatched input on Kernel 2 rejects with IdempotencyConflictException
        try {
            $bus2->execute(new OperationRequest(
                operation: 'test.write',
                input: ['name' => 'Beta'],
                context: new ExecutionContext($actor, 'corr-3', idempotencyKey: 'cross-kernel-key'),
            ));
            self::fail('Expected IdempotencyConflictException for mismatched payload on Kernel 2.');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('test.write', $e->operation());
            self::assertSame('cross-kernel-key', $e->idempotencyKey());
        }
        self::assertSame(1, $executions[0]);
    }

    public function testModuleValidatesIdempotencyTableAndTtlSeconds(): void
    {
        try {
            new DatabaseModule(new InMemoryConnection(), idempotencyTable: 'bad;idem');
            self::fail('Expected SchemaException for invalid idempotency table name.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        foreach ([0, -10] as $invalidTtl) {
            try {
                new DatabaseModule(new InMemoryConnection(), idempotencyTtlSeconds: $invalidTtl);
                self::fail(sprintf('Expected DatabaseException for invalid idempotency TTL %d.', $invalidTtl));
            } catch (DatabaseException $e) {
                self::assertStringContainsString((string) $invalidTtl, $e->getMessage());
            }
        }
    }
}

final class RecordingDatabaseLoggerFactory implements LoggerChannelFactoryInterface
{
    /** @var list<array{channel: string, level: string, message: string, context: array<mixed>}> */
    private array $records = [];

    public function channel(string $channel): LoggerInterface
    {
        return new class ($channel, $this) extends AbstractLogger {
            public function __construct(
                private readonly string $channel,
                private readonly RecordingDatabaseLoggerFactory $factory,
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
}
