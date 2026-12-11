<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ForeignKeyDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForeignKeyDefinitionTest extends TestCase
{
    public function testConstructsDefaultAndCompositeForeignKeys(): void
    {
        $fk = new ForeignKeyDefinition(
            name: 'fk_posts_user_id',
            columns: ['user_id'],
            referencedTable: 'users',
            referencedColumns: ['id'],
        );

        self::assertSame('fk_posts_user_id', $fk->name);
        self::assertSame(['user_id'], $fk->columns);
        self::assertSame('users', $fk->referencedTable);
        self::assertSame(['id'], $fk->referencedColumns);
        self::assertSame('RESTRICT', $fk->onDelete);
        self::assertSame('RESTRICT', $fk->onUpdate);

        $composite = new ForeignKeyDefinition(
            name: 'fk_items_tenant_user',
            columns: ['tenant_id', 'user_id'],
            referencedTable: 'tenant_users',
            referencedColumns: ['tenant_id', 'id'],
            onDelete: ' cascade ',
            onUpdate: 'set null',
        );

        self::assertSame(['tenant_id', 'user_id'], $composite->columns);
        self::assertSame(['tenant_id', 'id'], $composite->referencedColumns);
        self::assertSame('CASCADE', $composite->onDelete);
        self::assertSame('SET NULL', $composite->onUpdate);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedActionProvider(): iterable
    {
        yield 'RESTRICT' => ['RESTRICT'];
        yield 'CASCADE' => ['CASCADE'];
        yield 'SET NULL' => ['SET NULL'];
        yield 'NO ACTION' => ['NO ACTION'];
    }

    #[DataProvider('allowedActionProvider')]
    public function testAcceptsAllAllowedReferentialActions(string $action): void
    {
        $fk = new ForeignKeyDefinition(
            name: 'fk_test',
            columns: ['user_id'],
            referencedTable: 'users',
            referencedColumns: ['id'],
            onDelete: $action,
            onUpdate: $action,
        );

        self::assertSame($action, $fk->onDelete);
        self::assertSame($action, $fk->onUpdate);
    }

    public function testRejectsInvalidForeignKeyName(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid foreign key identifier');

        new ForeignKeyDefinition('bad fk', ['user_id'], 'users', ['id']);
    }

    public function testRejectsInvalidReferencedTable(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid referenced table identifier');

        new ForeignKeyDefinition('fk_posts_user', ['user_id'], 'users; DROP', ['id']);
    }

    public function testRejectsEmptyLocalColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('must include at least one local column');

        /** @phpstan-ignore argument.type */
        new ForeignKeyDefinition('fk_empty', [], 'users', ['id']);
    }

    public function testRejectsEmptyReferencedColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('must include at least one referenced column');

        /** @phpstan-ignore argument.type */
        new ForeignKeyDefinition('fk_empty', ['user_id'], 'users', []);
    }

    public function testRejectsInvalidLocalColumn(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid column identifier');

        new ForeignKeyDefinition('fk_bad_col', ['1invalid'], 'users', ['id']);
    }

    public function testRejectsInvalidReferencedColumn(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid column identifier');

        new ForeignKeyDefinition('fk_bad_ref', ['user_id'], 'users', ['bad-col']);
    }

    public function testRejectsDuplicateLocalColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('contains duplicate local column "user_id"');

        new ForeignKeyDefinition('fk_dup', ['user_id', 'user_id'], 'users', ['id', 'other_id']);
    }

    public function testRejectsDuplicateReferencedColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('contains duplicate referenced column "id"');

        new ForeignKeyDefinition('fk_dup', ['user_id', 'owner_id'], 'users', ['id', 'id']);
    }

    public function testRejectsMismatchedColumnCounts(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('same number of local (2) and referenced (1) columns');

        new ForeignKeyDefinition('fk_mismatch', ['tenant_id', 'user_id'], 'users', ['id']);
    }

    public function testRejectsInvalidOnDeleteAction(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('invalid onDelete action "DROP"');

        new ForeignKeyDefinition('fk_bad_del', ['user_id'], 'users', ['id'], onDelete: 'DROP');
    }

    public function testRejectsInvalidOnUpdateAction(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('invalid onUpdate action "SET DEFAULT"');

        new ForeignKeyDefinition('fk_bad_upd', ['user_id'], 'users', ['id'], onUpdate: 'SET DEFAULT');
    }

    public function testRejectsCaseInsensitiveDuplicateLocalColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('contains duplicate local column "UserId"');

        new ForeignKeyDefinition('fk_dup', ['userid', 'UserId'], 'users', ['id', 'other_id']);
    }

    public function testRejectsCaseInsensitiveDuplicateReferencedColumns(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('contains duplicate referenced column "ID"');

        new ForeignKeyDefinition('fk_dup', ['user_id', 'owner_id'], 'users', ['id', 'ID']);
    }

    public function testPreservesOriginalCasingForValidIdentifiers(): void
    {
        $fk = new ForeignKeyDefinition('fk_Posts_AuthorId', ['AuthorId'], 'Authors', ['Id']);

        self::assertSame('fk_Posts_AuthorId', $fk->name);
        self::assertSame(['AuthorId'], $fk->columns);
        self::assertSame('Authors', $fk->referencedTable);
        self::assertSame(['Id'], $fk->referencedColumns);
    }
}
