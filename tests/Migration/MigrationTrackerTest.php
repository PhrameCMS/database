<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Migration;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Migration\MigrationTracker;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class MigrationTrackerTest extends TestCase
{
    public function testMigrationTrackerHasZeroDoctrineCoupling(): void
    {
        $file = dirname(__DIR__, 2) . '/src/Migration/MigrationTracker.php';
        $contents = file_get_contents($file);

        self::assertNotFalse($contents);
        self::assertStringNotContainsStringIgnoringCase('Doctrine\\', $contents);
    }

    public function testEnsureSchemaIsIdempotentAndDefinesExpectedColumnsAndConstraints(): void
    {
        $fake = new FakeMigrationConnection();
        $tracker = new MigrationTracker($fake);

        $tracker->ensureSchema();
        $tracker->ensureSchema();

        self::assertSame(1, $fake->createTableCalls);
        self::assertArrayHasKey(MigrationTracker::DEFAULT_TABLE, $fake->blueprints);

        $blueprint = $fake->blueprints[MigrationTracker::DEFAULT_TABLE];
        $columnNames = array_map(static fn($c): string => $c->name, $blueprint->columns());
        self::assertSame(['id', 'module', 'version', 'applied_at'], $columnNames);
        self::assertSame(['id'], $blueprint->primaryKeyColumns());

        $indexes = $blueprint->indexes();
        self::assertCount(1, $indexes);
        self::assertTrue($indexes[0]->unique);
        self::assertSame(['module', 'version'], $indexes[0]->columns);

        $idColumn = $blueprint->columns()[0];
        self::assertSame(ColumnType::Integer, $idColumn->type);
        self::assertTrue($idColumn->autoIncrement);
    }

    public function testTracksVersionsPerModuleInChronologicalOrder(): void
    {
        $fake = new FakeMigrationConnection();
        $tracker = new MigrationTracker($fake, $fake->schema());

        self::assertFalse($tracker->hasRun('user', '0001_init'));
        self::assertSame([], $tracker->appliedVersions('user'));

        $tracker->markRun('user', '0002_roles');
        $tracker->markRun('config', '0001_kv');
        $tracker->markRun('user', '0001_init');

        self::assertTrue($tracker->hasRun('user', '0002_roles'));
        self::assertTrue($tracker->hasRun('user', '0001_init'));
        self::assertTrue($tracker->hasRun('config', '0001_kv'));
        self::assertFalse($tracker->hasRun('config', '0002_roles'));

        // Chronological insertion order (by id ASC), not alphabetical
        self::assertSame(['0002_roles', '0001_init'], $tracker->appliedVersions('user'));
        self::assertSame(['0001_kv'], $tracker->appliedVersions('config'));
    }

    public function testDuplicateMarkRunThrowsUniqueConstraintViolationException(): void
    {
        $fake = new FakeMigrationConnection();
        $tracker = new MigrationTracker($fake);

        $tracker->markRun('entity', '0001_nodes');

        $this->expectException(UniqueConstraintViolationException::class);

        $tracker->markRun('entity', '0001_nodes');
    }

    public function testRejectsInvalidTableNameAndEmptyModuleOrVersion(): void
    {
        $fake = new FakeMigrationConnection();

        try {
            new MigrationTracker($fake, null, 'bad;table');
            self::fail('Expected SchemaException for invalid table name.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        $tracker = new MigrationTracker($fake);

        foreach ([
            static fn() => $tracker->hasRun('', '0001'),
            static fn() => $tracker->hasRun('core', '   '),
            static fn() => $tracker->markRun('', '0001'),
            static fn() => $tracker->markRun('core', ''),
            static fn() => $tracker->appliedVersions('  '),
        ] as $call) {
            try {
                $call();
                self::fail('Expected DatabaseException for empty module/version.');
            } catch (DatabaseException $e) {
                self::assertStringContainsString('cannot be empty', $e->getMessage());
            }
        }
    }

    public function testAppliedVersionsRejectsCorruptNonStringVersionRow(): void
    {
        $fake = new FakeMigrationConnection();
        $tracker = new MigrationTracker($fake);
        $tracker->ensureSchema();
        $fake->rows[MigrationTracker::DEFAULT_TABLE][] = [
            'id' => 1,
            'module' => 'core',
            'version' => 12345,
            'applied_at' => '2026-01-01 00:00:00',
        ];

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Unexpected migration version value');

        $tracker->appliedVersions('core');
    }

    public function testMarkRunUsesInjectedClockAndNormalizesNonUtcTimezoneToUtc(): void
    {
        $fake = new FakeMigrationConnection();
        $frozenClock = new class (new DateTimeImmutable('2026-06-15 14:30:45', new DateTimeZone('+02:00'))) implements ClockInterface {
            public function __construct(
                private readonly DateTimeImmutable $now,
            ) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $tracker = new MigrationTracker($fake, null, MigrationTracker::DEFAULT_TABLE, $frozenClock);
        $tracker->markRun('core', '0001_init');

        $rows = $fake->rows[MigrationTracker::DEFAULT_TABLE];
        self::assertCount(1, $rows);
        self::assertSame('2026-06-15 12:30:45', $rows[0]['applied_at']);
    }

    public function testMarkRunDefaultsToUtcSystemClockWhenNoClockIsInjected(): void
    {
        $fake = new FakeMigrationConnection();
        $tracker = new MigrationTracker($fake);

        $before = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $tracker->markRun('core', '0001_default_clock');
        $after = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $rows = $fake->rows[MigrationTracker::DEFAULT_TABLE];
        self::assertCount(1, $rows);
        $appliedAt = $rows[0]['applied_at'];
        self::assertIsString($appliedAt);
        self::assertGreaterThanOrEqual($before, $appliedAt);
        self::assertLessThanOrEqual($after, $appliedAt);
    }
}

/**
 * Minimal pure-PHP fake connection/schema/query builder for testing MigrationTracker
 * completely decoupled from Doctrine DBAL.
 */
final class FakeMigrationConnection implements ConnectionInterface, SchemaBuilderInterface
{
    /** @var array<string, TableBlueprint> */
    public array $blueprints = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $rows = [];

    public int $createTableCalls = 0;

    private int $autoIncrement = 1;

    public function driverName(): string
    {
        return 'fake';
    }

    public function select(string $sql, array $params = []): array
    {
        return [];
    }

    public function execute(string $sql, array $params = []): int
    {
        return 0;
    }

    public function lastInsertId(?string $name = null): string
    {
        return (string) ($this->autoIncrement - 1);
    }

    public function beginTransaction(): void {}

    public function commit(): void {}

    public function rollback(): void {}

    public function inTransaction(): bool
    {
        return false;
    }

    public function transactional(callable $callback): mixed
    {
        return $callback($this);
    }

    public function afterCommit(callable $callback): void
    {
        $callback();
    }

    public function query(): QueryBuilderInterface
    {
        return new FakeMigrationQueryBuilder($this);
    }

    public function schema(): SchemaBuilderInterface
    {
        return $this;
    }

    public function createTable(string $name, callable $callback): void
    {
        $this->createTableCalls++;
        $blueprint = new TableBlueprint($name);
        $callback($blueprint);
        $this->blueprints[$name] = $blueprint;
        $this->rows[$name] = [];
    }

    public function alterTable(string $name, callable $callback): void {}

    public function dropTableIfExists(string $name): void
    {
        unset($this->blueprints[$name], $this->rows[$name]);
    }

    public function hasTable(string $name): bool
    {
        return isset($this->blueprints[$name]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        if (!isset($this->blueprints[$table])) {
            return false;
        }

        foreach ($this->blueprints[$table]->columns() as $col) {
            if ($col->name === $column) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertRow(string $table, array $values): int
    {
        foreach ($this->rows[$table] ?? [] as $existing) {
            if (($existing['module'] ?? null) === ($values['module'] ?? null)
                && ($existing['version'] ?? null) === ($values['version'] ?? null)
            ) {
                throw new UniqueConstraintViolationException('Duplicate (module, version).');
            }
        }

        $values['id'] = $this->autoIncrement++;
        $this->rows[$table][] = $values;

        return 1;
    }
}

final class FakeMigrationQueryBuilder implements QueryBuilderInterface
{
    private string $table = '';

    /** @var list<string> */
    private array $columns = [];

    /** @var list<array{string, string, mixed}> */
    private array $wheres = [];

    /** @var list<array{string, string}> */
    private array $orderBy = [];

    public function __construct(
        private readonly FakeMigrationConnection $connection,
    ) {}

    public function table(string $table): self
    {
        $this->table = $table;

        return $this;
    }

    public function select(string ...$columns): self
    {
        $this->columns = array_values($columns);

        return $this;
    }

    public function where(string $column, string $operator, mixed $value = null): self
    {
        $this->wheres[] = [$column, $operator, $value];

        return $this;
    }

    public function andWhere(string $column, string $operator, mixed $value = null): self
    {
        $this->wheres[] = [$column, $operator, $value];

        return $this;
    }

    public function orWhere(string $column, string $operator, mixed $value = null): self
    {
        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $this->orderBy[] = [$column, strtoupper($direction)];

        return $this;
    }

    public function limit(?int $limit): self
    {
        return $this;
    }

    public function offset(?int $offset): self
    {
        return $this;
    }

    public function get(): array
    {
        $rows = array_values(array_filter(
            $this->connection->rows[$this->table] ?? [],
            function (array $row): bool {
                foreach ($this->wheres as [$col, $op, $val]) {
                    if ($op === '=' && ($row[$col] ?? null) !== $val) {
                        return false;
                    }
                }

                return true;
            },
        ));

        if ($this->orderBy !== []) {
            [$col, $dir] = $this->orderBy[0];
            usort($rows, static function (array $a, array $b) use ($col, $dir): int {
                $cmp = ($a[$col] ?? null) <=> ($b[$col] ?? null);

                return $dir === 'DESC' ? -$cmp : $cmp;
            });
        }

        if ($this->columns === []) {
            return $rows;
        }

        return array_map(
            fn(array $row): array => array_intersect_key($row, array_flip($this->columns)),
            $rows,
        );
    }

    public function first(): ?array
    {
        return $this->get()[0] ?? null;
    }

    public function count(): int
    {
        return count($this->get());
    }

    public function insert(array $values): int
    {
        return $this->connection->insertRow($this->table, $values);
    }

    public function update(array $values): int
    {
        return 0;
    }

    public function delete(): int
    {
        return 0;
    }
}
