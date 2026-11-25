<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use Generator;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;

final class SchemaInstallRunnerTest extends TestCase
{
    public function testRunsInstallersInOrderIdempotentlyAndReportsStatus(): void
    {
        $connection = new InMemoryConnection();
        $schema = $connection->schema();
        $executionLog = [];

        $first = $this->createTableInstaller($schema, 'phrame.core', ['core_items', 'shared_meta'], $executionLog);
        $second = $this->createTableInstaller($schema, 'acme.shop', ['shop_orders', 'shared_meta', 'shop_lines'], $executionLog);

        $runner = new SchemaInstallRunner([$first, $second]);

        // Before install, neither installer is installed.
        self::assertSame([
            'phrame.core' => [
                'name' => 'phrame.core',
                'installed' => false,
                'tables' => ['core_items', 'shared_meta'],
            ],
            'acme.shop' => [
                'name' => 'acme.shop',
                'installed' => false,
                'tables' => ['shop_orders', 'shared_meta', 'shop_lines'],
            ],
        ], $runner->status());

        // First installAll() creates all tables in deterministic order and deduplicates tables preserving order.
        $firstReport = $runner->installAll();

        self::assertSame(['phrame.core', 'acme.shop'], $executionLog);
        self::assertSame(['phrame.core', 'acme.shop'], $firstReport->installers);
        self::assertSame(
            ['core_items', 'shared_meta', 'shop_orders', 'shop_lines'],
            $firstReport->tables,
        );
        self::assertSame([
            'phrame.core' => ['core_items', 'shared_meta'],
            'acme.shop' => ['shop_orders', 'shared_meta', 'shop_lines'],
        ], $firstReport->tablesByInstaller);
        self::assertSame([
            'installers' => ['phrame.core', 'acme.shop'],
            'tables' => ['core_items', 'shared_meta', 'shop_orders', 'shop_lines'],
            'tablesByInstaller' => [
                'phrame.core' => ['core_items', 'shared_meta'],
                'acme.shop' => ['shop_orders', 'shared_meta', 'shop_lines'],
            ],
        ], $firstReport->toArray());

        foreach (['core_items', 'shared_meta', 'shop_orders', 'shop_lines'] as $table) {
            self::assertTrue($schema->hasTable($table));
        }

        // After install, status() reflects installed: true for both.
        self::assertSame([
            'phrame.core' => [
                'name' => 'phrame.core',
                'installed' => true,
                'tables' => ['core_items', 'shared_meta'],
            ],
            'acme.shop' => [
                'name' => 'acme.shop',
                'installed' => true,
                'tables' => ['shop_orders', 'shared_meta', 'shop_lines'],
            ],
        ], $runner->status());

        // Second installAll() is idempotent and invokes both installers again cleanly.
        $secondReport = $runner->installAll();

        self::assertSame(['phrame.core', 'acme.shop', 'phrame.core', 'acme.shop'], $executionLog);
        self::assertSame($firstReport->toArray(), $secondReport->toArray());
    }

    public function testSupportsEmptyInstallerList(): void
    {
        $runner = new SchemaInstallRunner();

        self::assertSame([], $runner->status());

        $report = $runner->installAll();
        self::assertSame([], $report->installers);
        self::assertSame([], $report->tables);
        self::assertSame([], $report->tablesByInstaller);
    }

    public function testAcceptsSinglePassGeneratorIterableAndSupportsRepeatedCalls(): void
    {
        $connection = new InMemoryConnection();
        $schema = $connection->schema();
        $executionLog = [];

        $generator = (function () use ($schema, &$executionLog): Generator {
            yield $this->createTableInstaller($schema, 'acme.alpha', ['alpha_table'], $executionLog);
            yield $this->createTableInstaller($schema, 'acme.beta', ['beta_table'], $executionLog);
        })();

        $runner = new SchemaInstallRunner($generator);

        self::assertFalse($runner->status()['acme.alpha']['installed']);
        self::assertFalse($runner->status()['acme.beta']['installed']);

        $report = $runner->installAll();
        self::assertSame(['acme.alpha', 'acme.beta'], $report->installers);
        self::assertSame(['alpha_table', 'beta_table'], $report->tables);

        self::assertTrue($runner->status()['acme.alpha']['installed']);
        self::assertTrue($runner->status()['acme.beta']['installed']);
    }

    public function testPartialInstallationReflectsAccuratePerInstallerStatus(): void
    {
        $connection = new InMemoryConnection();
        $schema = $connection->schema();
        $executionLog = [];

        $first = $this->createTableInstaller($schema, 'acme.first', ['first_a', 'first_b'], $executionLog);
        $second = $this->createTableInstaller($schema, 'acme.second', ['second_a'], $executionLog);

        // Pre-create only one of first's two tables and all of second's tables.
        $schema->createTable('first_a', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->primaryKey('id');
        });
        $second->install();

        $runner = new SchemaInstallRunner([$first, $second]);
        $status = $runner->status();

        self::assertFalse($status['acme.first']['installed']);
        self::assertTrue($status['acme.second']['installed']);

        $runner->installAll();
        self::assertTrue($runner->status()['acme.first']['installed']);
        self::assertTrue($runner->status()['acme.second']['installed']);
    }

    public function testRejectsEmptyAndWhitespaceOnlyInstallerNames(): void
    {
        $connection = new InMemoryConnection();
        $schema = $connection->schema();
        $executionLog = [];

        foreach (['', '   ', "\t\n"] as $invalidName) {
            try {
                new SchemaInstallRunner([
                    $this->createTableInstaller($schema, $invalidName, ['some_table'], $executionLog),
                ]);
                self::fail(sprintf('Expected SchemaException for invalid installer name %s.', json_encode($invalidName)));
            } catch (SchemaException $e) {
                self::assertStringContainsString('cannot be empty', $e->getMessage());
            }
        }
    }

    public function testRejectsDuplicateInstallerNamesIncludingTrimmedCollisions(): void
    {
        $connection = new InMemoryConnection();
        $schema = $connection->schema();
        $executionLog = [];

        try {
            new SchemaInstallRunner([
                $this->createTableInstaller($schema, 'acme.shop', ['shop_a'], $executionLog),
                $this->createTableInstaller($schema, 'acme.shop', ['shop_b'], $executionLog),
            ]);
            self::fail('Expected SchemaException for duplicate installer name.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('Duplicate schema installer name "acme.shop"', $e->getMessage());
        }

        try {
            new SchemaInstallRunner([
                $this->createTableInstaller($schema, 'acme.shop', ['shop_a'], $executionLog),
                $this->createTableInstaller($schema, '  acme.shop  ', ['shop_b'], $executionLog),
            ]);
            self::fail('Expected SchemaException for trimmed duplicate installer name.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('Duplicate schema installer name "acme.shop"', $e->getMessage());
        }
    }

    public function testTrimsInstallerNameConsistentlyInReportAndStatus(): void
    {
        $connection = new InMemoryConnection();
        $schema = $connection->schema();
        $executionLog = [];

        $runner = new SchemaInstallRunner([
            $this->createTableInstaller($schema, ' acme.trimmed ', ['trimmed_table'], $executionLog),
        ]);

        $status = $runner->status();
        self::assertArrayHasKey('acme.trimmed', $status);
        self::assertSame('acme.trimmed', $status['acme.trimmed']['name']);

        $report = $runner->installAll();
        self::assertSame(['acme.trimmed'], $report->installers);
        self::assertSame(['acme.trimmed' => ['trimmed_table']], $report->tablesByInstaller);
    }

    /**
     * @param list<string> $tables
     * @param list<string> $executionLog
     */
    private function createTableInstaller(
        SchemaBuilderInterface $schema,
        string $name,
        array $tables,
        array &$executionLog,
    ): SchemaInstallerInterface {
        return new class ($schema, $name, $tables, $executionLog) implements SchemaInstallerInterface {
            /**
             * @param list<string> $tables
             * @param list<string> $executionLog
             */
            public function __construct(
                private readonly SchemaBuilderInterface $schema,
                private readonly string $name,
                private readonly array $tables,
                public array &$executionLog,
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
                $this->executionLog[] = $this->name;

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
    }
}
