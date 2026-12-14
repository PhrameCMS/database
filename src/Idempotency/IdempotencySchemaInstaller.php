<?php

declare(strict_types=1);

namespace PhrameCms\Database\Idempotency;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\TableBlueprint;

final class IdempotencySchemaInstaller implements SchemaInstallerInterface
{
    public const string INSTALLER_NAME = 'phrame.database.idempotency';

    public const string DEFAULT_TABLE = 'phrame_idempotency_records';

    private readonly SchemaBuilderInterface $schema;

    /**
     * @throws SchemaException
     */
    public function __construct(
        ConnectionInterface $connection,
        ?SchemaBuilderInterface $schema = null,
        private readonly string $tableName = self::DEFAULT_TABLE,
    ) {
        IdentifierValidator::assertValid($this->tableName, 'table');
        $this->schema = $schema ?? $connection->schema();
    }

    public function name(): string
    {
        return self::INSTALLER_NAME;
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [$this->tableName];
    }

    /**
     * @throws SchemaException
     */
    public function isInstalled(): bool
    {
        return $this->schema->hasTable($this->tableName);
    }

    /**
     * Idempotently creates the portable idempotency records table and indexes.
     *
     * @throws SchemaException
     */
    public function install(): void
    {
        if ($this->schema->hasTable($this->tableName)) {
            return;
        }

        $this->schema->createTable($this->tableName, static function (TableBlueprint $table): void {
            $table->column('actor_id', ColumnType::String, length: 191);
            $table->column('operation', ColumnType::String, length: 191);
            $table->column('idempotency_key', ColumnType::String, length: 255);
            $table->column('input_hash', ColumnType::String, nullable: true, length: 128);
            $table->column('result_json', ColumnType::Text);
            $table->column('created_at', ColumnType::DateTime);
            $table->column('expires_at', ColumnType::DateTime);
            $table->primaryKey('actor_id', 'operation', 'idempotency_key');
            $table->index(['expires_at']);
        });
    }
}
