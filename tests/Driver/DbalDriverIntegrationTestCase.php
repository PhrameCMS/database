<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use DateTimeImmutable;
use Doctrine\DBAL\Exception as DbalException;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Idempotency\DatabaseIdempotencyStore;
use PhrameCms\Database\Idempotency\IdempotencySchemaInstaller;
use PhrameCms\Database\Migration\MigrationTracker;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;

abstract class DbalDriverIntegrationTestCase extends TestCase
{
    protected DbalConnection $connection;

    abstract protected function createConnection(): DbalConnection;

    abstract protected function expectedDriverName(): string;

    protected function setUp(): void
    {
        $this->connection = $this->createConnection();
    }

    public function testDriverNameMatchesExpected(): void
    {
        self::assertSame($this->expectedDriverName(), $this->connection->driverName());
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

        // Alter table: add column and drop both unindexed and indexed columns
        $schema->alterTable('users', static function (TableBlueprint $table): void {
            $table->column('role', ColumnType::String, length: 32, default: 'member');
            $table->dropColumn('bio');
            $table->dropColumn('name');
        });

        self::assertTrue($schema->hasColumn('users', 'role'));
        self::assertFalse($schema->hasColumn('users', 'bio'));
        self::assertFalse($schema->hasColumn('users', 'name'));

        // Unique constraint violation translates to PhrameCms\Database\Exception\UniqueConstraintViolationException
        $this->connection->query()->table('users')->insert([
            'email' => 'alice@example.test',
            'created_at' => '2026-01-01 00:00:00',
        ]);

        try {
            $this->connection->query()->table('users')->insert([
                'email' => 'alice@example.test',
                'created_at' => '2026-01-01 00:00:01',
            ]);
            self::fail('Expected UniqueConstraintViolationException.');
        } catch (UniqueConstraintViolationException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }

        // Foreign key table creation + dropping a foreign-key column via alterTable
        $schema->createTable('posts', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::BigInt, autoIncrement: true);
            $table->column('user_id', ColumnType::Integer);
            $table->column('reviewer_id', ColumnType::Integer, nullable: true);
            $table->column('title', ColumnType::String, length: 200);
            $table->primaryKey('id');
            $table->foreignKey(['user_id'], 'users', ['id'], 'fk_posts_user', 'CASCADE', 'RESTRICT');
            $table->foreignKey(['reviewer_id'], 'users', ['id'], 'fk_posts_reviewer', 'SET NULL', 'RESTRICT');
        });
        self::assertTrue($schema->hasTable('posts'));

        $schema->alterTable('posts', static function (TableBlueprint $table): void {
            $table->dropColumn('reviewer_id');
        });
        self::assertFalse($schema->hasColumn('posts', 'reviewer_id'));
        self::assertTrue($schema->hasColumn('posts', 'user_id'));

        // dropTableIfExists works for both existing and non-existing tables
        $schema->dropTableIfExists('posts');
        self::assertFalse($schema->hasTable('posts'));
        $schema->dropTableIfExists('posts');
        $schema->dropTableIfExists('users');
        self::assertFalse($schema->hasTable('users'));
    }

    public function testAllColumnTypesRoundTripAndFiltering(): void
    {
        $this->connection->schema()->createTable('typed_items', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('code', ColumnType::String, length: 64);
            $table->column('body', ColumnType::Text);
            $table->column('count_val', ColumnType::Integer);
            $table->column('big_val', ColumnType::BigInt);
            $table->column('ratio', ColumnType::Float);
            $table->column('enabled', ColumnType::Boolean);
            $table->column('recorded_at', ColumnType::DateTime);
            $table->column('payload', ColumnType::Json, nullable: true);
            $table->primaryKey('id');
        });

        $longBody = str_repeat('Long text body. ', 20);
        $jsonPayload = '{"tags":["cms","sql"],"version":2}';

        $this->connection->query()->table('typed_items')->insert([
            'code' => 'item-a',
            'body' => $longBody,
            'count_val' => 42,
            'big_val' => 9007199254740991,
            'ratio' => 3.25,
            'enabled' => true,
            'recorded_at' => '2026-06-15 14:30:00',
            'payload' => $jsonPayload,
        ]);

        $this->connection->query()->table('typed_items')->insert([
            'code' => 'item-b',
            'body' => 'Secondary body',
            'count_val' => 7,
            'big_val' => 100,
            'ratio' => 0.5,
            'enabled' => false,
            'recorded_at' => '2026-06-16 09:00:00',
            'payload' => null,
        ]);

        $enabledRows = $this->connection->query()
            ->table('typed_items')
            ->where('enabled', '=', true)
            ->andWhere('ratio', '>', 1.0)
            ->andWhere('big_val', '>=', 9007199254740991)
            ->get();

        self::assertCount(1, $enabledRows);
        $row = $enabledRows[0];
        self::assertSame('item-a', $row['code']);
        self::assertSame($longBody, $row['body']);
        self::assertTrue(is_int($row['count_val']) || is_numeric($row['count_val']));
        self::assertSame(42, (int) $row['count_val']);
        self::assertTrue(is_int($row['big_val']) || is_numeric($row['big_val']));
        self::assertSame(9007199254740991, (int) $row['big_val']);
        self::assertTrue(is_float($row['ratio']) || is_numeric($row['ratio']));
        self::assertEqualsWithDelta(3.25, (float) $row['ratio'], 0.0001);
        self::assertTrue((bool) $row['enabled']);
        self::assertSame('2026-06-15 14:30:00', $row['recorded_at']);
        self::assertIsString($row['payload']);
        self::assertSame(
            json_decode($jsonPayload, true, 512, JSON_THROW_ON_ERROR),
            json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR),
        );

        $disabledRows = $this->connection->query()
            ->table('typed_items')
            ->where('enabled', '=', false)
            ->andWhere('payload', 'IS NULL')
            ->get();

        self::assertCount(1, $disabledRows);
        self::assertSame('item-b', $disabledRows[0]['code']);
        self::assertFalse((bool) $disabledRows[0]['enabled']);
    }

    public function testForeignKeyConstraintEnforcementAndCascadeDelete(): void
    {
        $schema = $this->connection->schema();

        $schema->createTable('authors', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('name', ColumnType::String, length: 120);
            $table->primaryKey('id');
        });

        $schema->createTable('books', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('author_id', ColumnType::String, length: 64);
            $table->column('title', ColumnType::String, length: 200);
            $table->primaryKey('id');
            $table->index(['author_id'], 'idx_books_author');
            $table->foreignKey(['author_id'], 'authors', ['id'], 'fk_books_author', 'CASCADE', 'CASCADE');
        });

        // Inserting a child referencing a missing parent must fail with QueryException (zero DBAL leak)
        try {
            $this->connection->query()->table('books')->insert([
                'id' => 'book-orphan',
                'author_id' => 'missing-author',
                'title' => 'Orphan Book',
            ]);
            self::fail('Expected QueryException on foreign key violation.');
        } catch (QueryException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }

        // Valid parent + child insert and ON DELETE CASCADE
        $this->connection->query()->table('authors')->insert([
            'id' => 'author-1',
            'name' => 'Ada',
        ]);
        $this->connection->query()->table('books')->insert([
            'id' => 'book-1',
            'author_id' => 'author-1',
            'title' => 'Notes on the Analytical Engine',
        ]);

        self::assertSame(1, $this->connection->query()->table('books')->count());

        $this->connection->query()->table('authors')->where('id', '=', 'author-1')->delete();

        self::assertSame(0, $this->connection->query()->table('authors')->count());
        self::assertSame(0, $this->connection->query()->table('books')->count());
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

        if ($this->connection->driverName() === 'pgsql') {
            self::assertSame('1', $this->connection->lastInsertId('articles_id_seq'));
        }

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

        if ($this->connection->driverName() === 'pgsql') {
            self::assertSame('4', $this->connection->lastInsertId('articles_id_seq'));

            try {
                $this->connection->lastInsertId('nonexistent_sequence_name');
                self::fail('Expected DatabaseException for invalid PostgreSQL sequence name.');
            } catch (DatabaseException $e) {
                self::assertNotInstanceOf(DbalException::class, $e);
            }
        }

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

    public function testTransactionCommitRollbackSavepointsAndAfterCommit(): void
    {
        $this->connection->schema()->createTable('ledger', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('entry', ColumnType::String, length: 64);
            $table->primaryKey('id');
            $table->uniqueIndex(['entry'], 'uniq_ledger_entry');
        });

        self::assertFalse($this->connection->inTransaction());

        // Committed transaction persists data, executes afterCommit in FIFO order, and returns callback value
        $events = [];
        $returnValue = $this->connection->transactional(static function (DbalConnection $conn) use (&$events): string {
            self::assertTrue($conn->inTransaction());
            $conn->query()->table('ledger')->insert(['entry' => 'committed']);
            $conn->afterCommit(static function () use (&$events): void {
                $events[] = 'first';
            });
            $conn->afterCommit(static function () use (&$events): void {
                $events[] = 'second';
            });

            return 'done';
        });

        self::assertSame('done', $returnValue);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(['first', 'second'], $events);
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // Thrown exception rolls back all writes inside transactional() and discards afterCommit callbacks
        try {
            $this->connection->transactional(static function (DbalConnection $conn) use (&$events): void {
                $conn->query()->table('ledger')->insert(['entry' => 'rolled_back']);
                $conn->afterCommit(static function () use (&$events): void {
                    $events[] = 'should-not-run';
                });

                throw new RuntimeException('abort transaction');
            });
        } catch (RuntimeException $e) {
            self::assertSame('abort transaction', $e->getMessage());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame(['first', 'second'], $events);
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // Nested transactional (savepoint): inner unique constraint failure rolls back cleanly without aborting outer
        $this->connection->transactional(static function (DbalConnection $outer): void {
            $outer->query()->table('ledger')->insert(['entry' => 'outer_before']);

            try {
                $outer->transactional(static function (DbalConnection $inner): void {
                    $inner->query()->table('ledger')->insert(['entry' => 'inner_discarded']);
                    // Duplicate triggers UniqueConstraintViolationException on all engines
                    $inner->query()->table('ledger')->insert(['entry' => 'committed']);
                });
                self::fail('Expected UniqueConstraintViolationException inside nested transaction.');
            } catch (UniqueConstraintViolationException) {
                // Savepoint rolled back; outer transaction must remain usable even on PostgreSQL
            }

            $outer->query()->table('ledger')->insert(['entry' => 'outer_after']);
        });

        $entries = array_column(
            $this->connection->query()->table('ledger')->select('entry')->orderBy('id', 'ASC')->get(),
            'entry',
        );
        self::assertSame(['committed', 'outer_before', 'outer_after'], $entries);

        // Manual begin/rollback
        $this->connection->beginTransaction();
        self::assertTrue($this->connection->inTransaction());
        $this->connection->query()->table('ledger')->insert(['entry' => 'manual_rollback']);
        $this->connection->rollback();
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(3, $this->connection->query()->table('ledger')->count());

        // Commit/rollback outside transaction translates to TransactionException
        try {
            $this->connection->commit();
            self::fail('Expected TransactionException.');
        } catch (TransactionException $e) {
            self::assertNotInstanceOf(DbalException::class, $e);
        }
    }

    public function testMigrationTrackerEndToEnd(): void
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

    public function testIdempotencySchemaInstallerAndStoreEndToEnd(): void
    {
        $installer = new IdempotencySchemaInstaller($this->connection);
        self::assertFalse($installer->isInstalled());

        // Idempotent installation across SQLite / PostgreSQL / MariaDB
        $installer->install();
        $installer->install();
        self::assertTrue($installer->isInstalled());

        $clock = new class (new DateTimeImmutable('2026-07-01 10:00:00+00:00')) implements ClockInterface {
            public function __construct(
                private DateTimeImmutable $now,
            ) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }

            public function setNow(string $timestamp): void
            {
                $this->now = new DateTimeImmutable($timestamp);
            }
        };

        $writer = new DatabaseIdempotencyStore($this->connection, $clock, ttlSeconds: 60);
        $reader = new DatabaseIdempotencyStore($this->connection, $clock, ttlSeconds: 60);

        $expected = new OperationResult(
            data: ['id' => 'node-1', 'ratio' => 2.0, 'published' => true],
            dryRun: false,
            diff: ['created' => ['node-1']],
            target: 'entity:page:node-1',
            beforeHash: null,
            afterHash: 'sha256:abc',
            meta: ['driver' => $this->expectedDriverName()],
        );

        $writer->put('actor:1', 'entity.create', 'idem-1', $expected, 'hash-1');
        $writer->put('actor:2', 'entity.create', 'idem-1', new OperationResult(data: ['other' => true]), 'hash-other');

        $replayed = $reader->get('actor:1', 'entity.create', 'idem-1', 'hash-1');
        self::assertNotNull($replayed);
        self::assertSame($expected->data, $replayed->data);
        self::assertSame($expected->diff, $replayed->diff);
        self::assertSame($expected->target, $replayed->target);
        self::assertSame($expected->afterHash, $replayed->afterHash);
        self::assertSame($expected->meta, $replayed->meta);

        // Input-hash mismatch rejects without overwriting
        try {
            $reader->get('actor:1', 'entity.create', 'idem-1', 'hash-wrong');
            self::fail('Expected IdempotencyConflictException on mismatched input hash.');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('entity.create', $e->operation());
            self::assertSame('idem-1', $e->idempotencyKey());
        }

        // Transactional put() works cleanly inside an active transaction (idempotent duplicate + nested savepoint insert)
        $this->connection->transactional(static function () use ($writer, $expected): void {
            $writer->put('actor:1', 'entity.create', 'idem-1', $expected, 'hash-1');
            $writer->put('actor:1', 'entity.create', 'idem-tx', new OperationResult(data: ['in_tx' => true]), 'hash-tx');
        });
        self::assertSame(['in_tx' => true], $reader->get('actor:1', 'entity.create', 'idem-tx', 'hash-tx')?->data);

        // Identical repeated hashless put() within the same second succeeds across all SQL engines (including MariaDB)
        $hashless = new OperationResult(data: ['hashless' => true]);
        $writer->put('actor:1', 'entity.create', 'idem-null', $hashless, null);
        $writer->put('actor:1', 'entity.create', 'idem-null', $hashless, null);
        self::assertSame(['hashless' => true], $reader->get('actor:1', 'entity.create', 'idem-null', null)?->data);

        // Advance clock past TTL: expired entries are not replayed and can be reused + pruned
        $clock->setNow('2026-07-01 10:01:00+00:00');
        self::assertNull($reader->get('actor:1', 'entity.create', 'idem-1', 'hash-1'));

        $writer->put('actor:1', 'entity.create', 'idem-1', new OperationResult(data: ['reused' => true]), 'hash-2');
        self::assertSame(['reused' => true], $reader->get('actor:1', 'entity.create', 'idem-1', 'hash-2')?->data);

        // actor:2/idem-1, actor:1/idem-tx, and actor:1/idem-null are expired; actor:1/idem-1 was refreshed
        self::assertSame(3, $reader->pruneExpired());
        self::assertSame(1, $this->connection->query()->table(DatabaseIdempotencyStore::DEFAULT_TABLE)->count());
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
