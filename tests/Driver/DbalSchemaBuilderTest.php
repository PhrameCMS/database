<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableDiff;
use Doctrine\DBAL\Types\Types;
use PhrameCms\Database\Driver\DbalSchemaBuilder;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;

final class DbalSchemaBuilderTest extends TestCase
{
    public function testCreateTableTranslatesAllColumnTypesConstraintsDefaultsAndQuotedIdentifiers(): void
    {
        $capturedTable = null;

        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects(self::once())
            ->method('createTable')
            ->willReturnCallback(static function (Table $table) use (&$capturedTable): void {
                $capturedTable = $table;
            });

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willReturn($schemaManager);

        $builder = new DbalSchemaBuilder($dbal);
        $builder->createTable('ArticleItems', static function (TableBlueprint $table): void {
            $table->column('Id', ColumnType::Integer, autoIncrement: true, unsigned: true);
            $table->column('AuthorId', ColumnType::BigInt);
            $table->column('Slug', ColumnType::String, length: 120);
            $table->column('Title', ColumnType::String, default: 'Untitled');
            $table->column('Body', ColumnType::Text, nullable: true);
            $table->column('Score', ColumnType::Float, default: 1.5);
            $table->column('Published', ColumnType::Boolean, default: false);
            $table->column('CreatedAt', ColumnType::DateTime);
            $table->column('Metadata', ColumnType::Json, nullable: true);
            $table->primaryKey('Id');
            $table->uniqueIndex(['Slug'], 'uniq_ArticleItems_Slug');
            $table->index(['AuthorId'], 'idx_ArticleItems_Author');
            $table->foreignKey(['AuthorId'], 'Users', ['Id'], 'fk_ArticleItems_Author', 'CASCADE', 'NO ACTION');
        });

        self::assertInstanceOf(Table::class, $capturedTable);
        self::assertSame('ArticleItems', $capturedTable->getObjectName()->getUnqualifiedName()->getValue());
        self::assertTrue($capturedTable->getColumn('Id')->getAutoincrement());
        self::assertTrue($capturedTable->getColumn('Id')->getUnsigned());
        self::assertSame(120, $capturedTable->getColumn('Slug')->getLength());
        self::assertSame(255, $capturedTable->getColumn('Title')->getLength());
        self::assertSame('Untitled', $capturedTable->getColumn('Title')->getDefault());
        self::assertFalse($capturedTable->getColumn('Body')->getNotnull());
        self::assertSame(1.5, $capturedTable->getColumn('Score')->getDefault());
        self::assertFalse($capturedTable->getColumn('Published')->getDefault());
        self::assertTrue($capturedTable->hasIndex('uniq_ArticleItems_Slug'));
        self::assertTrue($capturedTable->getIndex('uniq_ArticleItems_Slug')->isUnique());
        self::assertTrue($capturedTable->hasIndex('idx_ArticleItems_Author'));
        self::assertFalse($capturedTable->getIndex('idx_ArticleItems_Author')->isUnique());
        self::assertTrue($capturedTable->hasForeignKey('fk_ArticleItems_Author'));

        // Verify quoted DDL generation across SQLite, PostgreSQL, and MySQL so mixed-case identifiers match DbalQueryBuilder
        $pgSql = implode(";\n", (new PostgreSQLPlatform())->getCreateTableSQL($capturedTable));
        self::assertStringContainsString('CREATE TABLE "ArticleItems"', $pgSql);
        self::assertStringContainsString('"AuthorId"', $pgSql);
        self::assertStringContainsString('REFERENCES "Users" ("Id")', $pgSql);

        $mysqlSql = implode(";\n", (new MySQL80Platform())->getCreateTableSQL($capturedTable));
        self::assertStringContainsString('CREATE TABLE `ArticleItems`', $mysqlSql);
        self::assertStringContainsString('`AuthorId`', $mysqlSql);

        $sqliteSql = implode(";\n", (new SQLitePlatform())->getCreateTableSQL($capturedTable));
        self::assertStringContainsString('CREATE TABLE "ArticleItems"', $sqliteSql);
    }

    public function testCreateTableRejectsEmptyColumnsAndDroppedColumns(): void
    {
        $builder = new DbalSchemaBuilder(self::createStub(Connection::class));

        try {
            $builder->createTable('empty_table', static function (TableBlueprint $table): void {});
            self::fail('Expected SchemaException for table with no columns.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('without at least one column', $e->getMessage());
        }

        try {
            $builder->createTable('bad_table', static function (TableBlueprint $table): void {
                $table->column('id', ColumnType::Integer);
                $table->dropColumn('legacy');
            });
            self::fail('Expected SchemaException for dropColumn during createTable.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('Cannot drop columns while creating table', $e->getMessage());
        }
    }

    public function testAlterTableAddsAndDropsColumnsAndRemovesDanglingIndexesAndForeignKeys(): void
    {
        $existingTable = Table::editor()
            ->setQuotedName('users')
            ->addColumn(Column::editor()->setQuotedName('id')->setTypeName(Types::INTEGER)->create())
            ->addColumn(Column::editor()->setQuotedName('org_id')->setTypeName(Types::INTEGER)->create())
            ->addColumn(Column::editor()->setQuotedName('legacy')->setTypeName(Types::STRING)->setLength(64)->create())
            ->addIndex(
                Index::editor()
                    ->setQuotedName('idx_users_legacy')
                    ->setType(IndexType::REGULAR)
                    ->setQuotedColumnNames('legacy')
                    ->create(),
            )
            ->addForeignKeyConstraint(
                ForeignKeyConstraint::editor()
                    ->setQuotedName('fk_users_org')
                    ->setQuotedReferencingColumnNames('org_id')
                    ->setQuotedReferencedTableName('orgs')
                    ->setQuotedReferencedColumnNames('id')
                    ->create(),
            )
            ->addForeignKeyConstraint(
                ForeignKeyConstraint::editor()
                    ->setQuotedName('fk_users_legacy')
                    ->setQuotedReferencingColumnNames('legacy')
                    ->setQuotedReferencedTableName('legacy_refs')
                    ->setQuotedReferencedColumnNames('code')
                    ->create(),
            )
            ->create();

        $capturedDiff = null;

        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects(self::once())
            ->method('introspectTableByQuotedName')
            ->with('users')
            ->willReturn($existingTable);
        $schemaManager->expects(self::once())
            ->method('createComparator')
            ->willReturn(new Comparator(new SQLitePlatform()));
        $schemaManager->expects(self::once())
            ->method('alterTable')
            ->willReturnCallback(static function (TableDiff $diff) use (&$capturedDiff): void {
                $capturedDiff = $diff;
            });

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willReturn($schemaManager);

        (new DbalSchemaBuilder($dbal))->alterTable('users', static function (TableBlueprint $table): void {
            $table->dropColumn('legacy');
            $table->column('email', ColumnType::String, length: 191, nullable: true);
            $table->uniqueIndex(['email'], 'uniq_users_email');
        });

        self::assertInstanceOf(TableDiff::class, $capturedDiff);
        self::assertCount(1, $capturedDiff->getAddedColumns());
        self::assertCount(1, $capturedDiff->getDroppedColumns());
        self::assertCount(1, $capturedDiff->getAddedIndexes());
        self::assertCount(1, $capturedDiff->getDroppedIndexes());
        self::assertCount(1, $capturedDiff->getDroppedForeignKeys());
    }

    public function testAlterTableSkipsExecutionWhenDiffIsEmpty(): void
    {
        $existingTable = Table::editor()
            ->setQuotedName('users')
            ->addColumn(Column::editor()->setQuotedName('id')->setTypeName(Types::INTEGER)->create())
            ->create();

        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableByQuotedName')->willReturn($existingTable);
        $schemaManager->method('createComparator')->willReturn(new Comparator(new SQLitePlatform()));
        $schemaManager->expects(self::never())->method('alterTable');

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willReturn($schemaManager);

        (new DbalSchemaBuilder($dbal))->alterTable('users', static function (TableBlueprint $table): void {});
    }

    public function testHasTableHasColumnAndDropTableIfExistsUsesMatchedIntrospectedTableName(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableNames')->willReturn([
            OptionallyQualifiedName::quoted('UserProfiles'),
            OptionallyQualifiedName::unquoted('users'),
        ]);
        $schemaManager->method('introspectTableColumnsByQuotedName')
            ->willReturnMap([
                ['UserProfiles', null, [Column::editor()->setQuotedName('Email')->setTypeName(Types::STRING)->setLength(255)->create()]],
                ['missing', null, []],
            ]);

        $droppedSqlNames = [];
        $schemaManager->expects(self::exactly(2))
            ->method('dropTable')
            ->willReturnCallback(static function (string $name) use (&$droppedSqlNames): void {
                $droppedSqlNames[] = $name;
            });

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willReturn($schemaManager);
        $dbal->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());

        $builder = new DbalSchemaBuilder($dbal);

        self::assertTrue($builder->hasTable('UserProfiles'));
        self::assertTrue($builder->hasTable('Users'));
        self::assertFalse($builder->hasTable('missing'));
        self::assertTrue($builder->hasColumn('UserProfiles', 'email'));
        self::assertFalse($builder->hasColumn('UserProfiles', 'phone'));
        self::assertFalse($builder->hasColumn('missing', 'id'));

        $builder->dropTableIfExists('missing');
        $builder->dropTableIfExists('UserProfiles');
        $builder->dropTableIfExists('Users');

        self::assertSame(['"UserProfiles"', '"users"'], $droppedSqlNames);
    }

    public function testUnsafeIdentifiersThrowSchemaException(): void
    {
        $builder = new DbalSchemaBuilder(self::createStub(Connection::class));

        foreach (['users; DROP TABLE x', '1bad', ''] as $unsafe) {
            try {
                $builder->hasTable($unsafe);
                self::fail('Expected SchemaException for hasTable: ' . $unsafe);
            } catch (SchemaException) {
                $this->addToAssertionCount(1);
            }

            try {
                $builder->hasColumn('users', $unsafe);
                self::fail('Expected SchemaException for hasColumn: ' . $unsafe);
            } catch (SchemaException) {
                $this->addToAssertionCount(1);
            }

            try {
                $builder->dropTableIfExists($unsafe);
                self::fail('Expected SchemaException for dropTableIfExists: ' . $unsafe);
            } catch (SchemaException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTranslatesDbalExceptionsToSchemaException(): void
    {
        $driverException = new class ('ddl failed on pgsql://app:demo-direct-pass@db.local/app; password=demo-direct-kv', null, 57) extends AbstractException {};
        $dbalException = new DriverException($driverException, new Query('DDL', [], []));

        $schemaManager = self::createStub(AbstractSchemaManager::class);
        $schemaManager->method('createTable')->willThrowException($dbalException);
        $schemaManager->method('introspectTableByQuotedName')->willThrowException($dbalException);
        $schemaManager->method('introspectTableNames')->willThrowException($dbalException);
        $schemaManager->method('introspectTableColumnsByQuotedName')->willThrowException($dbalException);

        $dbal = self::createStub(Connection::class);
        $dbal->method('createSchemaManager')->willReturn($schemaManager);

        $builder = new DbalSchemaBuilder($dbal);

        foreach ([
            static fn() => $builder->createTable('t', static function (TableBlueprint $b): void {
                $b->column('id', ColumnType::Integer);
            }),
            static fn() => $builder->alterTable('t', static function (TableBlueprint $b): void {
                $b->column('a', ColumnType::String);
            }),
            static fn() => $builder->hasTable('t'),
            static fn() => $builder->hasColumn('t', 'id'),
        ] as $call) {
            try {
                $call();
                self::fail('Expected SchemaException.');
            } catch (SchemaException $e) {
                self::assertSame(57, $e->getCode());
                self::assertNull($e->getPrevious());
                self::assertStringContainsString('ddl failed', $e->getMessage());
                self::assertStringContainsString('pgsql://app:[REDACTED]@db.local/app', $e->getMessage());
                self::assertStringContainsString('password=[REDACTED]', $e->getMessage());
                self::assertStringNotContainsString('demo-direct-pass', $e->getMessage());
                self::assertStringNotContainsString('demo-direct-kv', $e->getMessage());
            }
        }

        // Also test dropTable exception translation when table exists
        $dropManager = self::createStub(AbstractSchemaManager::class);
        $dropManager->method('introspectTableNames')->willReturn([OptionallyQualifiedName::quoted('t')]);
        $dropManager->method('dropTable')->willThrowException($dbalException);

        $dropDbal = self::createStub(Connection::class);
        $dropDbal->method('createSchemaManager')->willReturn($dropManager);
        $dropDbal->method('getDatabasePlatform')->willReturn(new SQLitePlatform());

        try {
            (new DbalSchemaBuilder($dropDbal))->dropTableIfExists('t');
            self::fail('Expected SchemaException.');
        } catch (SchemaException $e) {
            self::assertSame(57, $e->getCode());
            self::assertNull($e->getPrevious());
            self::assertStringContainsString('ddl failed', $e->getMessage());
            self::assertStringContainsString('pgsql://app:[REDACTED]@db.local/app', $e->getMessage());
            self::assertStringNotContainsString('demo-direct-pass', $e->getMessage());
        }
    }
}
