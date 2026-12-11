<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\IndexDefinition;
use PHPUnit\Framework\TestCase;

final class IndexDefinitionTest extends TestCase
{
    public function testConstructsRegularAndUniqueIndexes(): void
    {
        $regular = new IndexDefinition('idx_users_created', ['created_at']);
        self::assertSame('idx_users_created', $regular->name);
        self::assertSame(['created_at'], $regular->columns);
        self::assertFalse($regular->unique);

        $unique = new IndexDefinition('uniq_migrations_mod_ver', ['module', 'version'], true);
        self::assertSame('uniq_migrations_mod_ver', $unique->name);
        self::assertSame(['module', 'version'], $unique->columns);
        self::assertTrue($unique->unique);
    }

    public function testRejectsInvalidIndexName(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid index identifier');

        new IndexDefinition('idx-bad', ['email']);
    }

    public function testRejectsEmptyColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Index "idx_empty" must include at least one column.');

        /** @phpstan-ignore argument.type */
        new IndexDefinition('idx_empty', []);
    }

    public function testRejectsInvalidColumnIdentifier(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid column identifier');

        new IndexDefinition('idx_users', ['email; DROP TABLE users']);
    }

    public function testRejectsDuplicateColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Index "idx_dup" contains duplicate column "email".');

        new IndexDefinition('idx_dup', ['email', 'email']);
    }

    public function testRejectsCaseInsensitiveDuplicateColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Index "idx_dup" contains duplicate column "EMAIL".');

        new IndexDefinition('idx_dup', ['email', 'EMAIL']);
    }

    public function testPreservesOriginalCasingForValidIdentifiers(): void
    {
        $index = new IndexDefinition('idx_Users_CreatedAt', ['UserId', 'CreatedAt'], true);

        self::assertSame('idx_Users_CreatedAt', $index->name);
        self::assertSame(['UserId', 'CreatedAt'], $index->columns);
    }
}
