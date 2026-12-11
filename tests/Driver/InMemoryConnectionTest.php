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

        // Parent tables required for foreign key references
        $schema->createTable('users', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->primaryKey('id');
        });
        $schema->createTable('orgs', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->primaryKey('id');
        });
        $conn->query()->table('users')->insert(['id' => 1]);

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

    public function testForeignKeyDdlValidationDropProtectionAndAlterIntegrity(): void
    {
        $conn = new InMemoryConnection();
        $schema = $conn->schema();

        // createTable referencing a missing table throws SchemaException
        try {
            $schema->createTable('orphan_child', static function (TableBlueprint $table): void {
                $table->column('id', ColumnType::Integer);
                $table->column('parent_id', ColumnType::Integer);
                $table->primaryKey('id');
                $table->foreignKey(['parent_id'], 'missing_parent', ['id'], 'fk_missing_parent');
            });
            self::fail('Expected SchemaException for missing referenced table.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }

        $schema->createTable('parents', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('code', ColumnType::String, length: 32);
            $table->primaryKey('id');
            $table->uniqueIndex(['code'], 'uniq_parents_code');
        });

        // createTable referencing a missing column on an existing table throws SchemaException
        try {
            $schema->createTable('bad_ref_col', static function (TableBlueprint $table): void {
                $table->column('id', ColumnType::Integer);
                $table->column('parent_id', ColumnType::Integer);
                $table->primaryKey('id');
                $table->foreignKey(['parent_id'], 'parents', ['missing_col'], 'fk_bad_ref_col');
            });
            self::fail('Expected SchemaException for missing referenced column.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('does not exist', $e->getMessage());
        }

        $schema->createTable('children', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('parent_code', ColumnType::String, length: 32);
            $table->primaryKey('id');
        });

        $conn->query()->table('parents')->insert(['id' => 1, 'code' => 'P1']);
        $conn->query()->table('children')->insert(['id' => 10, 'parent_code' => 'MISSING']);

        // alterTable adding FK fails when existing rows violate referential integrity
        try {
            $schema->alterTable('children', static function (TableBlueprint $table): void {
                $table->foreignKey(['parent_code'], 'parents', ['code'], 'fk_children_parent_code');
            });
            self::fail('Expected SchemaException when existing rows violate newly added FK.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('referential integrity', $e->getMessage());
        }

        // Fix orphan row, then adding FK succeeds
        $conn->query()->table('children')->where('id', '=', 10)->update(['parent_code' => 'P1']);
        $schema->alterTable('children', static function (TableBlueprint $table): void {
            $table->foreignKey(['parent_code'], 'parents', ['code'], 'fk_children_parent_code');
        });

        // Dropping referenced parent column via alterTable throws SchemaException
        try {
            $schema->alterTable('parents', static function (TableBlueprint $table): void {
                $table->dropColumn('code');
            });
            self::fail('Expected SchemaException when dropping referenced parent column.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('referenced by foreign key', $e->getMessage());
        }

        // Dropping referenced parent table throws SchemaException while child references it
        try {
            $schema->dropTableIfExists('parents');
            self::fail('Expected SchemaException when dropping referenced parent table.');
        } catch (SchemaException $e) {
            self::assertStringContainsString('referenced by foreign key', $e->getMessage());
        }
        self::assertTrue($schema->hasTable('parents'));

        // Dropping child table first allows dropping parent table cleanly
        $schema->dropTableIfExists('children');
        $schema->dropTableIfExists('parents');
        self::assertFalse($schema->hasTable('children'));
        self::assertFalse($schema->hasTable('parents'));
    }

    public function testForeignKeyMultiLevelCascadesAtomicitySelfReferenceAndCompositeKeys(): void
    {
        $conn = new InMemoryConnection();
        $schema = $conn->schema();

        // Multi-level cascade: orgs -> projects (CASCADE) -> tasks (RESTRICT)
        $schema->createTable('orgs', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->primaryKey('id');
        });
        $schema->createTable('projects', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('org_id', ColumnType::Integer);
            $table->primaryKey('id');
            $table->foreignKey(['org_id'], 'orgs', ['id'], 'fk_projects_org', 'CASCADE', 'CASCADE');
        });
        $schema->createTable('tasks', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('project_id', ColumnType::Integer);
            $table->primaryKey('id');
            $table->foreignKey(['project_id'], 'projects', ['id'], 'fk_tasks_project', 'RESTRICT', 'RESTRICT');
        });

        $conn->query()->table('orgs')->insert(['id' => 1]);
        $conn->query()->table('projects')->insert(['id' => 10, 'org_id' => 1]);
        $conn->query()->table('tasks')->insert(['id' => 100, 'project_id' => 10]);

        // Deleting org cascades to project, which is blocked by task RESTRICT -> fully atomic (no rows deleted)
        try {
            $conn->query()->table('orgs')->where('id', '=', 1)->delete();
            self::fail('Expected QueryException when nested RESTRICT blocks cascade delete.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(1, $conn->query()->table('orgs')->count());
        self::assertSame(1, $conn->query()->table('projects')->count());
        self::assertSame(1, $conn->query()->table('tasks')->count());

        // Deleting task first allows org delete to cascade through projects
        $conn->query()->table('tasks')->where('id', '=', 100)->delete();
        self::assertSame(1, $conn->query()->table('orgs')->where('id', '=', 1)->delete());
        self::assertSame(0, $conn->query()->table('orgs')->count());
        self::assertSame(0, $conn->query()->table('projects')->count());

        // ON DELETE SET NULL / ON UPDATE SET NULL on NOT NULL column throws QueryException atomically
        $schema->createTable('strict_parents', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->primaryKey('id');
        });
        $schema->createTable('strict_children', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('parent_id', ColumnType::Integer);
            $table->primaryKey('id');
            $table->foreignKey(['parent_id'], 'strict_parents', ['id'], 'fk_strict_set_null', 'SET NULL', 'SET NULL');
        });
        $conn->query()->table('strict_parents')->insert(['id' => 1]);
        $conn->query()->table('strict_children')->insert(['id' => 1, 'parent_id' => 1]);

        try {
            $conn->query()->table('strict_parents')->where('id', '=', 1)->delete();
            self::fail('Expected QueryException for ON DELETE SET NULL on NOT NULL column.');
        } catch (QueryException $e) {
            self::assertStringContainsString('cannot be null', $e->getMessage());
        }
        self::assertSame(1, $conn->query()->table('strict_parents')->count());

        try {
            $conn->query()->table('strict_parents')->where('id', '=', 1)->update(['id' => 2]);
            self::fail('Expected QueryException for ON UPDATE SET NULL on NOT NULL column.');
        } catch (QueryException $e) {
            self::assertStringContainsString('cannot be null', $e->getMessage());
        }
        self::assertNotNull($conn->query()->table('strict_parents')->where('id', '=', 1)->first());

        // Self-referencing FK: insert, ON UPDATE CASCADE, ON DELETE CASCADE chain, and dropTableIfExists
        $schema->createTable('categories', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('parent_id', ColumnType::Integer, nullable: true);
            $table->primaryKey('id');
            $table->foreignKey(['parent_id'], 'categories', ['id'], 'fk_categories_parent', 'CASCADE', 'CASCADE');
        });

        $conn->query()->table('categories')->insert(['id' => 1, 'parent_id' => null]);
        $conn->query()->table('categories')->insert(['id' => 2, 'parent_id' => 1]);
        $conn->query()->table('categories')->insert(['id' => 3, 'parent_id' => 2]);
        // Self-pointing row succeeds
        $conn->query()->table('categories')->insert(['id' => 4, 'parent_id' => 4]);

        // Updating root id cascades to direct child
        self::assertSame(1, $conn->query()->table('categories')->where('id', '=', 1)->update(['id' => 10]));
        $child2 = $conn->query()->table('categories')->where('id', '=', 2)->first();
        self::assertNotNull($child2);
        self::assertSame(10, $child2['parent_id']);

        // Deleting root cascades down the full tree (10 -> 2 -> 3), leaving self-pointing row 4
        self::assertSame(1, $conn->query()->table('categories')->where('id', '=', 10)->delete());
        self::assertSame([4], array_column($conn->query()->table('categories')->get(), 'id'));

        // Self-referencing table can be dropped directly
        $schema->dropTableIfExists('categories');
        self::assertFalse($schema->hasTable('categories'));

        // Composite FK with MATCH SIMPLE partial-NULL semantics
        $schema->createTable('tenants', static function (TableBlueprint $table): void {
            $table->column('region', ColumnType::String, length: 16);
            $table->column('code', ColumnType::String, length: 16);
            $table->primaryKey('region', 'code');
        });
        $schema->createTable('tenant_items', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
            $table->column('region', ColumnType::String, length: 16, nullable: true);
            $table->column('code', ColumnType::String, length: 16, nullable: true);
            $table->primaryKey('id');
            $table->foreignKey(['region', 'code'], 'tenants', ['region', 'code'], 'fk_items_tenant', 'SET NULL', 'CASCADE');
        });

        $conn->query()->table('tenants')->insert(['region' => 'eu', 'code' => 'a1']);
        // Partial NULL satisfies MATCH SIMPLE without matching parent
        $conn->query()->table('tenant_items')->insert(['id' => 1, 'region' => 'eu', 'code' => null]);
        $conn->query()->table('tenant_items')->insert(['id' => 2, 'region' => 'eu', 'code' => 'a1']);

        // Non-null mismatch is rejected
        try {
            $conn->query()->table('tenant_items')->insert(['id' => 3, 'region' => 'eu', 'code' => 'missing']);
            self::fail('Expected QueryException for composite FK mismatch.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Composite ON UPDATE CASCADE updates both columns
        $conn->query()->table('tenants')->where('region', '=', 'eu')->update(['code' => 'a2']);
        $item2 = $conn->query()->table('tenant_items')->where('id', '=', 2)->first();
        self::assertNotNull($item2);
        self::assertSame('a2', $item2['code']);

        // Composite ON DELETE SET NULL nulls both FK columns
        $conn->query()->table('tenants')->where('region', '=', 'eu')->delete();
        $item2After = $conn->query()->table('tenant_items')->where('id', '=', 2)->first();
        self::assertNotNull($item2After);
        self::assertNull($item2After['region']);
        self::assertNull($item2After['code']);
    }
}
