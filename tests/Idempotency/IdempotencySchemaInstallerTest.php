<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Idempotency;

use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Idempotency\IdempotencySchemaInstaller;
use PHPUnit\Framework\TestCase;

final class IdempotencySchemaInstallerTest extends TestCase
{
    public function testInstallsPortableSchemaIdempotentlyWithCompositeKeyAndIndexes(): void
    {
        $connection = new InMemoryConnection();
        $installer = new IdempotencySchemaInstaller($connection);

        self::assertSame(IdempotencySchemaInstaller::INSTALLER_NAME, $installer->name());
        self::assertSame(IdempotencySchemaInstaller::DEFAULT_TABLE, $installer->tableName());
        self::assertSame([IdempotencySchemaInstaller::DEFAULT_TABLE], $installer->tables());
        self::assertFalse($installer->isInstalled());

        $installer->install();

        self::assertTrue($installer->isInstalled());
        self::assertTrue($connection->schema()->hasTable(IdempotencySchemaInstaller::DEFAULT_TABLE));

        foreach ([
            'actor_id',
            'operation',
            'idempotency_key',
            'input_hash',
            'result_json',
            'created_at',
            'expires_at',
        ] as $column) {
            self::assertTrue(
                $connection->schema()->hasColumn(IdempotencySchemaInstaller::DEFAULT_TABLE, $column),
                sprintf('Expected column "%s" to exist.', $column),
            );
        }

        // Insert a record and confirm a second install() is a safe no-op that preserves data.
        $connection->query()->table(IdempotencySchemaInstaller::DEFAULT_TABLE)->insert([
            'actor_id' => 'user:1',
            'operation' => 'config.set',
            'idempotency_key' => 'key-1',
            'input_hash' => 'hash-a',
            'result_json' => '{"data":{},"dry_run":false}',
            'created_at' => '2026-01-01 00:00:00',
            'expires_at' => '2026-01-02 00:00:00',
        ]);

        $installer->install();
        self::assertSame(1, $connection->query()->table(IdempotencySchemaInstaller::DEFAULT_TABLE)->count());

        // Composite uniqueness on (actor_id, operation, idempotency_key)
        $this->expectException(UniqueConstraintViolationException::class);
        $connection->query()->table(IdempotencySchemaInstaller::DEFAULT_TABLE)->insert([
            'actor_id' => 'user:1',
            'operation' => 'config.set',
            'idempotency_key' => 'key-1',
            'input_hash' => 'hash-b',
            'result_json' => '{"data":{},"dry_run":false}',
            'created_at' => '2026-01-01 00:00:01',
            'expires_at' => '2026-01-02 00:00:01',
        ]);
    }

    public function testSupportsCustomTableAndExplicitSchemaAndRejectsInvalidTableName(): void
    {
        $connection = new InMemoryConnection();
        $installer = new IdempotencySchemaInstaller(
            connection: $connection,
            schema: $connection->schema(),
            tableName: 'custom_idempotency',
        );

        self::assertSame('custom_idempotency', $installer->tableName());
        self::assertSame(['custom_idempotency'], $installer->tables());
        self::assertFalse($installer->isInstalled());

        $installer->install();
        self::assertTrue($installer->isInstalled());
        self::assertTrue($connection->schema()->hasTable('custom_idempotency'));

        $this->expectException(SchemaException::class);
        new IdempotencySchemaInstaller($connection, tableName: 'bad;table');
    }
}
