<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InMemoryConnectionTest extends TestCase
{
    public function testInMemoryDriverFilesHaveZeroDoctrineCoupling(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        foreach ([
            $root . '/Driver/InMemoryConnection.php',
            $root . '/Driver/InMemoryQueryBuilder.php',
            $root . '/Driver/InMemorySchemaBuilder.php',
            $root . '/Driver/InMemoryStore.php',
            $root . '/DatabaseModule.php',
        ] as $file) {
            $contents = file_get_contents($file);
            self::assertNotFalse($contents);
            self::assertStringNotContainsStringIgnoringCase('Doctrine\\', $contents, $file);
        }
    }

    public function testRawSqlSelectAndExecuteThrowQueryException(): void
    {
        $conn = new InMemoryConnection();

        try {
            $conn->select('SELECT 1');
            self::fail('Expected QueryException for raw select().');
        } catch (QueryException $e) {
            self::assertStringContainsString('not supported', $e->getMessage());
        }

        try {
            $conn->execute('DELETE FROM users');
            self::fail('Expected QueryException for raw execute().');
        } catch (QueryException $e) {
            self::assertStringContainsString('not supported', $e->getMessage());
        }
    }

    public function testNestedTransactionsAndDdlSnapshotRollback(): void
    {
        $conn = new InMemoryConnection();
        $conn->schema()->createTable('items', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('name', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });

        $conn->query()->table('items')->insert(['name' => 'base']);
        self::assertSame('1', $conn->lastInsertId());

        // Outer transaction
        $conn->beginTransaction();
        $conn->query()->table('items')->insert(['name' => 'outer']);
        self::assertSame('2', $conn->lastInsertId());

        // Inner transaction rolls back only inner changes (including DDL)
        $conn->beginTransaction();
        $conn->query()->table('items')->insert(['name' => 'inner']);
        $conn->schema()->createTable('ephemeral', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
        });
        self::assertTrue($conn->schema()->hasTable('ephemeral'));
        self::assertSame('3', $conn->lastInsertId());

        $conn->rollback();

        self::assertTrue($conn->inTransaction());
        self::assertFalse($conn->schema()->hasTable('ephemeral'));
        self::assertSame('2', $conn->lastInsertId());
        self::assertSame(2, $conn->query()->table('items')->count());

        // Outer rollback restores base state and original lastInsertId
        $conn->rollback();

        self::assertFalse($conn->inTransaction());
        self::assertSame('1', $conn->lastInsertId());
        self::assertSame(1, $conn->query()->table('items')->count());
    }

    public function testTransactionalHandlesCallbackThatManuallyRolledBackBeforeThrowing(): void
    {
        $conn = new InMemoryConnection();

        try {
            $conn->transactional(static function (InMemoryConnection $c): void {
                $c->rollback();

                throw new RuntimeException('after manual rollback');
            });
        } catch (RuntimeException $e) {
            self::assertSame('after manual rollback', $e->getMessage());
            self::assertFalse($conn->inTransaction());
        }
    }

    public function testExplicitAutoIncrementIdAdvancesSequenceAndNonAutoIncrementTracksRowId(): void
    {
        $conn = new InMemoryConnection();
        $conn->schema()->createTable('numbered', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('label', ColumnType::String, length: 32);
            $table->primaryKey('id');
        });

        $conn->query()->table('numbered')->insert(['id' => 10, 'label' => 'explicit']);
        self::assertSame('10', $conn->lastInsertId());

        $conn->query()->table('numbered')->insert(['label' => 'auto_after_explicit']);
        self::assertSame('11', $conn->lastInsertId());

        // Explicit lower ID must not rewind the sequence
        $conn->query()->table('numbered')->insert(['id' => 3, 'label' => 'lower']);
        self::assertSame('3', $conn->lastInsertId());

        $conn->query()->table('numbered')->insert(['label' => 'next']);
        self::assertSame('12', $conn->lastInsertId());

        // Table without autoIncrement still updates lastInsertId
        $conn->schema()->createTable('kv', static function (TableBlueprint $table): void {
            $table->column('k', ColumnType::String, length: 32);
            $table->column('v', ColumnType::String, length: 32);
            $table->primaryKey('k');
        });
        $conn->query()->table('kv')->insert(['k' => 'a', 'v' => '1']);
        self::assertSame('1', $conn->lastInsertId());
        $conn->query()->table('kv')->insert(['k' => 'b', 'v' => '2']);
        self::assertSame('2', $conn->lastInsertId());
    }

    public function testInsertAndUpdateValidateNotNullAndColumnCoercionAndRegexSafeLike(): void
    {
        $conn = new InMemoryConnection();
        $conn->schema()->createTable('metrics', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('code', ColumnType::String, length: 64);
            $table->column('amount', ColumnType::Float);
            $table->column('enabled', ColumnType::Boolean, default: false);
            $table->primaryKey('id');
        });

        // Missing required NOT NULL column without default
        try {
            $conn->query()->table('metrics')->insert(['code' => 'x']);
            self::fail('Expected QueryException for missing NOT NULL column.');
        } catch (QueryException $e) {
            self::assertStringContainsString('has no default value', $e->getMessage());
        }

        // Explicit null for NOT NULL column on insert
        try {
            $conn->query()->table('metrics')->insert(['code' => null, 'amount' => 1]);
            self::fail('Expected QueryException for null in NOT NULL column.');
        } catch (QueryException $e) {
            self::assertStringContainsString('cannot be null', $e->getMessage());
        }

        // Int coerced to float on Float column; special regex chars in LIKE; numeric string comparison
        $conn->query()->table('metrics')->insert(['code' => '01', 'amount' => 5, 'enabled' => true]);
        $conn->query()->table('metrics')->insert(['code' => '1', 'amount' => 10.5, 'enabled' => false]);
        $conn->query()->table('metrics')->insert(['code' => 'a+b.(c)[1]', 'amount' => 2.5, 'enabled' => true]);

        // Update setting NOT NULL column to null fails
        try {
            $conn->query()->table('metrics')->where('code', '=', '01')->update(['code' => null]);
            self::fail('Expected QueryException for updating NOT NULL column to null.');
        } catch (QueryException $e) {
            self::assertStringContainsString('cannot be null', $e->getMessage());
        }

        $row01 = $conn->query()->table('metrics')->where('code', '=', '01')->first();
        self::assertNotNull($row01);
        self::assertSame('01', $row01['code']);
        self::assertSame(5.0, $row01['amount']);

        // Numeric strings compare lexicographically, NOT numerically ('01' != '1')
        self::assertSame(1, $conn->query()->table('metrics')->where('code', '=', '01')->count());
        self::assertSame(1, $conn->query()->table('metrics')->where('code', '=', '1')->count());

        // Boolean column matches both bool and 0/1
        self::assertSame(2, $conn->query()->table('metrics')->where('enabled', '=', true)->count());
        self::assertSame(2, $conn->query()->table('metrics')->where('enabled', '=', 1)->count());
        self::assertSame(1, $conn->query()->table('metrics')->where('enabled', '=', false)->count());
        self::assertSame(1, $conn->query()->table('metrics')->where('enabled', '=', 0)->count());
        self::assertSame(2, $conn->query()->table('metrics')->where('enabled', 'LIKE', '1')->count());

        // LIKE escapes regex metacharacters properly
        $special = $conn->query()->table('metrics')->where('code', 'LIKE', 'a+b.(c)[_]%')->get();
        self::assertCount(1, $special);
        self::assertSame('a+b.(c)[1]', $special[0]['code']);

        // select('*', 'code') works cleanly
        $mixedSelect = $conn->query()->table('metrics')->select('*', 'code')->where('code', '=', '01')->get();
        self::assertCount(1, $mixedSelect);
        self::assertSame('01', $mixedSelect[0]['code']);
        self::assertSame(5.0, $mixedSelect[0]['amount']);

        // Multi-row update failing unique constraint is atomic (no partial updates persisted)
        $conn->schema()->alterTable('metrics', static function (TableBlueprint $table): void {
            $table->uniqueIndex(['code'], 'uniq_metrics_code');
        });

        try {
            $conn->query()->table('metrics')->update(['code' => 'same']);
            self::fail('Expected UniqueConstraintViolationException on multi-row duplicate update.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(
            ['01', '1', 'a+b.(c)[1]'],
            array_column($conn->query()->table('metrics')->orderBy('id')->get(), 'code'),
        );
    }

    public function testSchemaValidationAndAlterTableEdgeCases(): void
    {
        $conn = new InMemoryConnection();
        $schema = $conn->schema();

        // createTable referencing unknown PK / index / FK columns throws SchemaException
        foreach ([
            static function (TableBlueprint $t): void {
                $t->column('id', ColumnType::Integer);
                $t->primaryKey('missing');
            },
            static function (TableBlueprint $t): void {
                $t->column('id', ColumnType::Integer);
                $t->uniqueIndex(['missing'], 'uniq_missing');
            },
            static function (TableBlueprint $t): void {
                $t->column('id', ColumnType::Integer);
                $t->foreignKey(['missing'], 'other', ['id'], 'fk_missing');
            },
            static function (TableBlueprint $t): void {
                $t->column('Name', ColumnType::String);
                $t->column('name', ColumnType::String);
            },
        ] as $callback) {
            try {
                $schema->createTable('bad', $callback);
                self::fail('Expected SchemaException.');
            } catch (SchemaException) {
                $this->addToAssertionCount(1);
            }
        }

        // Valid table with FK and rows
        $schema->createTable('docs', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('owner_id', ColumnType::Integer);
            $table->column('slug', ColumnType::String, length: 64);
            $table->column('tag', ColumnType::String, length: 32, nullable: true);
            $table->primaryKey('id');
            $table->foreignKey(['owner_id'], 'users', ['id'], 'fk_docs_owner');
            $table->index(['slug'], 'idx_docs_slug');
        });

        $conn->query()->table('docs')->insert(['owner_id' => 1, 'slug' => 'dup', 'tag' => 'a']);
        $conn->query()->table('docs')->insert(['owner_id' => 1, 'slug' => 'dup', 'tag' => 'b']);

        // alterTable errors: drop non-existent column, drop PK column, duplicate column,
        // NOT NULL column without default on non-empty table, duplicate index, unique index on duplicate data,
        // duplicate FK, nullable PK, duplicate PK values
        $invalidAlters = [
            static fn(TableBlueprint $t): TableBlueprint => $t->dropColumn('missing'),
            static fn(TableBlueprint $t): TableBlueprint => $t->dropColumn('id'),
            static fn(TableBlueprint $t): TableBlueprint => $t->column('slug', ColumnType::String),
            static fn(TableBlueprint $t): TableBlueprint => $t->column('required_no_default', ColumnType::String),
            static fn(TableBlueprint $t): TableBlueprint => $t->index(['tag'], 'idx_docs_slug'),
            static fn(TableBlueprint $t): TableBlueprint => $t->uniqueIndex(['slug'], 'uniq_docs_slug'),
            static fn(TableBlueprint $t): TableBlueprint => $t->foreignKey(['owner_id'], 'users', ['id'], 'fk_docs_owner'),
            static fn(TableBlueprint $t): TableBlueprint => $t->primaryKey('tag'),
            static fn(TableBlueprint $t): TableBlueprint => $t->primaryKey('slug'),
        ];

        foreach ($invalidAlters as $alter) {
            try {
                $schema->alterTable('docs', static function (TableBlueprint $table) use ($alter): void {
                    $alter($table);
                });
                self::fail('Expected SchemaException for invalid alterTable operation.');
            } catch (SchemaException) {
                $this->addToAssertionCount(1);
            }
        }

        // Dropping column referenced by FK succeeds and removes dangling FK; adding FK and changing PK succeed
        $schema->alterTable('docs', static function (TableBlueprint $table): void {
            $table->dropColumn('owner_id');
            $table->column('org_id', ColumnType::Integer, nullable: true);
            $table->foreignKey(['org_id'], 'orgs', ['id'], 'fk_docs_org');
        });

        self::assertFalse($schema->hasColumn('docs', 'owner_id'));
        self::assertTrue($schema->hasColumn('docs', 'org_id'));

        // Table without PK can be assigned a new PK via alterTable when values are unique
        $schema->createTable('codes', static function (TableBlueprint $table): void {
            $table->column('code', ColumnType::String, length: 32);
        });
        $conn->query()->table('codes')->insert(['code' => 'c1']);
        $conn->query()->table('codes')->insert(['code' => 'c2']);
        $schema->alterTable('codes', static function (TableBlueprint $table): void {
            $table->primaryKey('code');
        });

        $this->expectException(UniqueConstraintViolationException::class);
        $conn->query()->table('codes')->insert(['code' => 'c1']);
    }

    public function testSchemaBuilderRejectsInvalidIdentifiers(): void
    {
        $schema = (new InMemoryConnection())->schema();

        foreach ([
            static fn(): bool => $schema->hasTable('bad;table'),
            static fn(): bool => $schema->hasColumn('bad;table', 'id'),
            static fn(): bool => $schema->hasColumn('users', 'bad;col'),
            static function () use ($schema): void {
                $schema->dropTableIfExists('bad;table');
            },
        ] as $call) {
            try {
                $call();
                self::fail('Expected SchemaException for invalid identifier.');
            } catch (SchemaException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQueryBuilderValidatesMissingColumnsOnSelectWhereAndOrderBy(): void
    {
        $conn = new InMemoryConnection();
        $conn->schema()->createTable('items', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
        });

        foreach ([
            static fn(): array => $conn->query()->table('items')->select('missing_col')->get(),
            static fn(): array => $conn->query()->table('items')->where('missing_col', '=', 1)->get(),
            static fn(): array => $conn->query()->table('items')->orderBy('missing_col')->get(),
        ] as $call) {
            try {
                $call();
                self::fail('Expected QueryException for missing column.');
            } catch (QueryException $e) {
                self::assertStringContainsString('does not exist', $e->getMessage());
            }
        }
    }
}
