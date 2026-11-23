<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use Doctrine\DBAL\Exception as DbalException;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Migration\MigrationTracker;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DbalSqliteIntegrationTest extends TestCase
{
    private DbalConnection $connection;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $this->connection = DbalConnection::fromDsn('sqlite::memory:');
    }

    public function testDriverNameIsSqlite(): void
    {
        self::assertSame('sqlite', $this->connection->driverName());
    }

    public function testSchemaLifecycleCreateAlterDropAndUniqueViolation(): void
    {
        $schema = $this->connection->schema();

        self::assertFalse($schema->hasTable('users'));
        self::assertFalse($schema->hasColumn('users', 'id'));

        $schema->createTable('users', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('email', ColumnType::String, length: 191);
            $table->column('name', ColumnType::String, length: 120);
            $table->column('bio', ColumnType::Text, nullable: true);
            $table->column('age', ColumnType::Integer, nullable: true);
            $table->column('score', ColumnType::Float, default: 0.0);
            $table->column('active', ColumnType::Boolean, default: true);
            $table->column('created_at', ColumnType::DateTime);
            $table->column('meta', ColumnType::Json, nullable: true);
            $table->primaryKey('id');
            $table->uniqueIndex(['email'], 'uniq_users_email');
            $table->index(['name'], 'idx_users_name');
        });

        self::assertTrue($schema->hasTable('users'));
        self::assertTrue($schema->hasColumn('users', 'id'));
        self::assertTrue($schema->hasColumn('users', 'email'));
        self::assertTrue($schema->hasColumn('users', 'bio'));
        self::assertFalse($schema->hasColumn('users', 'nonexistent'));

        // Alter table: add column and drop column
        $schema->alterTable('users', static function (TableBlueprint $table): void {
            $table->column('role', ColumnType::String, length: 32, default: 'member');
            $table->dropColumn('bio');
        });

        self::assertTrue($schema->hasColumn('users', 'role'));
        self::assertFalse($schema->hasColumn('users', 'bio'));

        // Unique constraint violation translates to PhrameCms\Database\Exception\UniqueConstraintViolationException
        $this->connection->query()->table('users')->insert([
            'email' => 'alice@example.test',
            'name' => 'Alice',
            'created_at' => '2026-01-01 00:00:00',
        ]);

        try {
            $this->connection->query()->table('users')->insert([
                'email' => 'alice@example.test',
                'name' => 'Alice Clone',
                'created_at' => '2026-01-01 00:00:01',
            ]);
            self::fail('Expected UniqueConstraintViolationException.');
        } catch (UniqueConstraintViolationException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }

        // Foreign key table creation works
        $schema->createTable('posts', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::BigInt, autoIncrement: true);
            $table->column('user_id', ColumnType::Integer);
            $table->column('title', ColumnType::String, length: 200);
            $table->primaryKey('id');
            $table->foreignKey(['user_id'], 'users', ['id'], 'fk_posts_user', 'CASCADE', 'RESTRICT');
        });
        self::assertTrue($schema->hasTable('posts'));

        // dropTableIfExists works for both existing and non-existing tables
        $schema->dropTableIfExists('posts');
        self::assertFalse($schema->hasTable('posts'));
        $schema->dropTableIfExists('posts');
        $schema->dropTableIfExists('users');
        self::assertFalse($schema->hasTable('users'));
    }

    public function testCrudFilteringSortingPaginationAndCount(): void
    {
        $this->connection->schema()->createTable('articles', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('title', ColumnType::String, length: 120);
            $table->column('status', ColumnType::String, length: 32);
            $table->column('views', ColumnType::Integer);
            $table->column('published_at', ColumnType::DateTime, nullable: true);
            $table->primaryKey('id');
        });

        $qb = $this->connection->query()->table('articles');
        self::assertSame(1, $qb->insert([
            'title' => 'Alpha Guide',
            'status' => 'published',
            'views' => 100,
            'published_at' => '2026-01-01 10:00:00',
        ]));
        $firstId = $this->connection->lastInsertId();
        self::assertSame('1', $firstId);

        $this->connection->query()->table('articles')->insert([
            'title' => 'Beta Draft',
            'status' => 'draft',
            'views' => 5,
            'published_at' => null,
        ]);
        $this->connection->query()->table('articles')->insert([
            'title' => 'Gamma Guide',
            'status' => 'published',
            'views' => 250,
            'published_at' => '2026-01-02 10:00:00',
        ]);
        $this->connection->query()->table('articles')->insert([
            'title' => 'Delta Notes',
            'status' => 'archived',
            'views' => 50,
            'published_at' => '2026-01-03 10:00:00',
        ]);
        self::assertSame('4', $this->connection->lastInsertId());

        // Compound WHERE + LIKE + IS NOT NULL + ORDER BY + LIMIT/OFFSET
        $guides = $this->connection->query()
            ->table('articles')
            ->select('id', 'title', 'views')
            ->where('status', '=', 'published')
            ->andWhere('title', 'LIKE', '%Guide')
            ->andWhere('published_at', 'IS NOT NULL')
            ->orderBy('views', 'DESC')
            ->get();

        self::assertCount(2, $guides);
        self::assertSame('Gamma Guide', $guides[0]['title']);
        self::assertSame('Alpha Guide', $guides[1]['title']);

        // IS NULL
        $drafts = $this->connection->query()
            ->table('articles')
            ->where('published_at', 'IS NULL')
            ->get();
        self::assertCount(1, $drafts);
        self::assertSame('Beta Draft', $drafts[0]['title']);

        // IN (non-empty and empty) + comparison operators
        $selected = $this->connection->query()
            ->table('articles')
            ->where('status', 'IN', ['published', 'archived'])
            ->andWhere('views', '>=', 50)
            ->andWhere('views', '<=', 250)
            ->andWhere('views', '!=', 999)
            ->orderBy('views', 'ASC')
            ->limit(2)
            ->offset(1)
            ->get();

        self::assertCount(2, $selected);
        self::assertSame('Alpha Guide', $selected[0]['title']);
        self::assertSame('Gamma Guide', $selected[1]['title']);

        self::assertSame(
            [],
            $this->connection->query()->table('articles')->where('id', 'IN', [])->get(),
        );

        // OR WHERE + COUNT + first()
        $orQuery = $this->connection->query()
            ->table('articles')
            ->where('views', '<', 10)
            ->orWhere('views', '>', 200);

        self::assertSame(2, $orQuery->count());
        $topRow = $this->connection->query()
            ->table('articles')
            ->orderBy('views', 'DESC')
            ->first();
        self::assertNotNull($topRow);
        self::assertSame('Gamma Guide', $topRow['title']);

        // UPDATE
        $updated = $this->connection->query()
            ->table('articles')
            ->where('status', '=', 'draft')
            ->update(['status' => 'published', 'published_at' => '2026-01-05 00:00:00']);
        self::assertSame(1, $updated);
        self::assertSame(
            3,
            $this->connection->query()->table('articles')->where('status', '=', 'published')->count(),
        );

        // DELETE
        $deleted = $this->connection->query()
            ->table('articles')
            ->where('status', '=', 'archived')
            ->delete();
        self::assertSame(1, $deleted);
        self::assertSame(3, $this->connection->query()->table('articles')->count());
    }

    public function testInvalidOperatorsAndUnsafeIdentifiersAreRejected(): void
    {
        try {
            $this->connection->query()->table('users; DROP TABLE users');
            self::fail('Expected QueryException for unsafe table identifier.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->connection->query()->table('users')->where('id', '= 1 OR 1=1 --', 1);
            self::fail('Expected QueryException for disallowed operator.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->connection->schema()->hasTable('users; DROP TABLE users');
            self::fail('Expected SchemaException for unsafe schema table identifier.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testTransactionCommitAndExceptionRollback(): void
    {
        $this->connection->schema()->createTable('ledger', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('entry', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });

        self::assertFalse($this->connection->inTransaction());

        // Committed transaction persists data and returns callback value
        $returnValue = $this->connection->transactional(static function (DbalConnection $conn): string {
            self::assertTrue($conn->inTransaction());
            $conn->query()->table('ledger')->insert(['entry' => 'committed']);

            return 'done';
        });

        self::assertSame('done', $returnValue);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // Thrown exception rolls back all writes inside transactional()
        try {
            $this->connection->transactional(static function (DbalConnection $conn): void {
                $conn->query()->table('ledger')->insert(['entry' => 'rolled_back']);

                throw new RuntimeException('abort transaction');
            });
        } catch (RuntimeException $e) {
            self::assertSame('abort transaction', $e->getMessage());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // Manual begin/rollback
        $this->connection->beginTransaction();
        self::assertTrue($this->connection->inTransaction());
        $this->connection->query()->table('ledger')->insert(['entry' => 'manual_rollback']);
        $this->connection->rollback();
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // Commit/rollback outside transaction translates to TransactionException
        try {
            $this->connection->commit();
            self::fail('Expected TransactionException.');
        } catch (TransactionException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }
    }

    public function testMigrationTrackerEndToEndOnSqlite(): void
    {
        $tracker = new MigrationTracker($this->connection);

        // Idempotent schema setup
        $tracker->ensureSchema();
        $tracker->ensureSchema();
        self::assertTrue($this->connection->schema()->hasTable(MigrationTracker::DEFAULT_TABLE));

        self::assertFalse($tracker->hasRun('core', '0001_init'));
        self::assertSame([], $tracker->appliedVersions('core'));

        $tracker->markRun('core', '0001_init');
        $tracker->markRun('user', '0001_users');
        $tracker->markRun('core', '0002_indexes');

        self::assertTrue($tracker->hasRun('core', '0001_init'));
        self::assertTrue($tracker->hasRun('core', '0002_indexes'));
        self::assertTrue($tracker->hasRun('user', '0001_users'));
        self::assertFalse($tracker->hasRun('user', '0002_indexes'));

        self::assertSame(['0001_init', '0002_indexes'], $tracker->appliedVersions('core'));
        self::assertSame(['0001_users'], $tracker->appliedVersions('user'));

        // Re-marking an already applied migration throws UniqueConstraintViolationException
        $this->expectException(UniqueConstraintViolationException::class);
        $tracker->markRun('core', '0001_init');
    }

    public function testZeroDbalExceptionsLeakOnDatabaseErrors(): void
    {
        try {
            $this->connection->select('SELECT * FROM nonexistent_table');
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }

        try {
            $this->connection->execute('INVALID SQL STATEMENT');
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }

        try {
            $this->connection->schema()->alterTable('nonexistent_table', static function (TableBlueprint $table): void {
                $table->column('x', ColumnType::Integer);
            });
            self::fail('Expected SchemaException.');
        } catch (SchemaException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }

        try {
            $this->connection->lastInsertId();
            self::fail('Expected DatabaseException when no insert occurred.');
        } catch (DatabaseException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }
    }
}
