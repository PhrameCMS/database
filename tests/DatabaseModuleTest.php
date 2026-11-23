<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\MigrationTrackerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Migration\MigrationTracker;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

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
}
