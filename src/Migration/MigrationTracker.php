<?php

declare(strict_types=1);

namespace PhrameCms\Database\Migration;

use DateTimeZone;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\MigrationTrackerInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\TableBlueprint;
use Psr\Clock\ClockInterface;

final class MigrationTracker implements MigrationTrackerInterface
{
    public const string DEFAULT_TABLE = 'phrame_migrations';

    private readonly SchemaBuilderInterface $schema;

    private readonly ClockInterface $clock;

    /**
     * @throws DatabaseException
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        ?SchemaBuilderInterface $schema = null,
        private readonly string $tableName = self::DEFAULT_TABLE,
        ?ClockInterface $clock = null,
    ) {
        IdentifierValidator::assertValid($this->tableName, 'table');
        $this->schema = $schema ?? $connection->schema();
        $this->clock = $clock ?? new SystemClock(new DateTimeZone('UTC'));
    }

    /**
     * Idempotently ensures the migration tracking table exists.
     *
     * @throws DatabaseException
     */
    public function ensureSchema(): void
    {
        if ($this->schema->hasTable($this->tableName)) {
            return;
        }

        $this->schema->createTable($this->tableName, static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('module', ColumnType::String, length: 128);
            $table->column('version', ColumnType::String, length: 128);
            $table->column('applied_at', ColumnType::DateTime);
            $table->primaryKey('id');
            $table->uniqueIndex(['module', 'version']);
        });
    }

    /**
     * @throws DatabaseException
     */
    public function hasRun(string $module, string $version): bool
    {
        self::assertNonEmpty($module, 'module');
        self::assertNonEmpty($version, 'version');

        $this->ensureSchema();

        $row = $this->connection->query()
            ->table($this->tableName)
            ->select('id')
            ->where('module', '=', $module)
            ->andWhere('version', '=', $version)
            ->first();

        return $row !== null;
    }

    /**
     * @throws DatabaseException
     */
    public function markRun(string $module, string $version): void
    {
        self::assertNonEmpty($module, 'module');
        self::assertNonEmpty($version, 'version');

        $this->ensureSchema();

        $appliedAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        $this->connection->query()
            ->table($this->tableName)
            ->insert([
                'module' => $module,
                'version' => $version,
                'applied_at' => $appliedAt,
            ]);
    }

    /**
     * @return list<string>
     * @throws DatabaseException
     */
    public function appliedVersions(string $module): array
    {
        self::assertNonEmpty($module, 'module');

        $this->ensureSchema();

        $rows = $this->connection->query()
            ->table($this->tableName)
            ->select('version')
            ->where('module', '=', $module)
            ->orderBy('id', 'ASC')
            ->get();

        $versions = [];
        foreach ($rows as $row) {
            $version = $row['version'] ?? null;

            if (!is_string($version)) {
                throw new DatabaseException(sprintf(
                    'Unexpected migration version value of type "%s".',
                    get_debug_type($version),
                ));
            }

            $versions[] = $version;
        }

        return $versions;
    }

    /**
     * @throws DatabaseException
     */
    private static function assertNonEmpty(string $value, string $label): void
    {
        if (trim($value) === '') {
            throw new DatabaseException(sprintf('Migration %s cannot be empty.', $label));
        }
    }
}
