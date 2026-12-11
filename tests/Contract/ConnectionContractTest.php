<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Contract;

use PhrameCms\Database\Contract\ConnectionInterface;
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
use stdClass;

/**
 * Shared behavioral parity contract test suite executed identically against
 * both InMemoryConnection and DbalConnection (SQLite in CI).
 */
abstract class ConnectionContractTest extends TestCase
{
    protected ConnectionInterface $connection;

    abstract protected function createConnection(): ConnectionInterface;

    abstract protected function expectedDriverName(): string;

    protected function setUp(): void
    {
        $this->connection = $this->createConnection();
    }

    public function testDriverNameMatchesExpectedDriver(): void
    {
        self::assertSame($this->expectedDriverName(), $this->connection->driverName());
    }

    public function testSchemaLifecycleCreateAlterHasTableHasColumnAndDrop(): void
    {
        $schema = $this->connection->schema();

        self::assertFalse($schema->hasTable('users'));
        self::assertFalse($schema->hasColumn('users', 'id'));

        $schema->createTable('users', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('email', ColumnType::String, length: 191);
            $table->column('name', ColumnType::String, length: 120);
            $table->column('bio', ColumnType::Text, nullable: true);
            $table->column('score', ColumnType::Float, default: 1.5);
            $table->column('active', ColumnType::Boolean, default: true);
            $table->column('created_at', ColumnType::DateTime);
            $table->column('meta', ColumnType::Json, nullable: true);
            $table->primaryKey('id');
            $table->uniqueIndex(['email'], 'uniq_users_email');
            $table->index(['bio'], 'idx_users_bio');
        });

        self::assertTrue($schema->hasTable('users'));
        self::assertTrue($schema->hasColumn('users', 'id'));
        self::assertTrue($schema->hasColumn('users', 'email'));
        self::assertTrue($schema->hasColumn('users', 'EMAIL'));
        self::assertTrue($schema->hasColumn('users', 'bio'));
        self::assertFalse($schema->hasColumn('users', 'nonexistent'));

        $this->connection->query()->table('users')->insert([
            'email' => 'alice@example.test',
            'name' => 'Alice',
            'bio' => 'Initial bio',
            'created_at' => '2026-01-01 00:00:00',
        ]);

        // Alter table: add default & nullable columns, add unique index, and drop an indexed column
        $schema->alterTable('users', static function (TableBlueprint $table): void {
            $table->column('role', ColumnType::String, length: 32, default: 'member');
            $table->column('nickname', ColumnType::String, length: 64, nullable: true);
            $table->uniqueIndex(['nickname'], 'uniq_users_nickname');
            $table->dropColumn('bio');
        });

        self::assertTrue($schema->hasColumn('users', 'role'));
        self::assertTrue($schema->hasColumn('users', 'nickname'));
        self::assertFalse($schema->hasColumn('users', 'bio'));

        $alice = $this->connection->query()->table('users')->where('email', '=', 'alice@example.test')->first();
        self::assertNotNull($alice);
        self::assertSame('member', $alice['role']);
        self::assertNull($alice['nickname']);
        self::assertArrayNotHasKey('bio', $alice);
        self::assertTrue((bool) $alice['active']);
        self::assertSame(1.5, $alice['score']);

        // Creating a table referencing users via foreign key works
        $schema->createTable('posts', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::BigInt, autoIncrement: true);
            $table->column('user_id', ColumnType::Integer);
            $table->column('title', ColumnType::String, length: 200);
            $table->primaryKey('id');
            $table->foreignKey(['user_id'], 'users', ['id'], 'fk_posts_user', 'CASCADE', 'RESTRICT');
        });
        self::assertTrue($schema->hasTable('posts'));

        // dropTableIfExists is idempotent
        $schema->dropTableIfExists('posts');
        self::assertFalse($schema->hasTable('posts'));
        $schema->dropTableIfExists('posts');

        $schema->dropTableIfExists('users');
        self::assertFalse($schema->hasTable('users'));
    }

    public function testSchemaErrorsThrowSchemaException(): void
    {
        $schema = $this->connection->schema();

        try {
            $schema->createTable('empty_table', static function (TableBlueprint $table): void {});
            self::fail('Expected SchemaException for empty table.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        try {
            $schema->createTable('drop_on_create', static function (TableBlueprint $table): void {
                $table->column('id', ColumnType::Integer);
                $table->dropColumn('old_col');
            });
            self::fail('Expected SchemaException for dropColumn during createTable.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        try {
            $schema->alterTable('missing_table', static function (TableBlueprint $table): void {
                $table->column('x', ColumnType::Integer);
            });
            self::fail('Expected SchemaException for alterTable on missing table.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }

        $schema->createTable('items', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer);
        });

        try {
            $schema->createTable('items', static function (TableBlueprint $table): void {
                $table->column('id', ColumnType::Integer);
            });
            self::fail('Expected SchemaException for duplicate createTable.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testCrudInsertUpdateDeleteAndLastInsertId(): void
    {
        // Calling lastInsertId() before any insert throws DatabaseException
        try {
            $this->connection->lastInsertId();
            self::fail('Expected DatabaseException before first insert.');
        } catch (DatabaseException) {
            $this->addToAssertionCount(1);
        }

        $this->createArticlesTable();

        $affected = $this->connection->query()->table('articles')->insert([
            'title' => 'First Article',
            'status' => 'draft',
            'views' => 10,
            'published_at' => null,
        ]);
        self::assertSame(1, $affected);
        self::assertSame('1', $this->connection->lastInsertId());

        $this->connection->query()->table('articles')->insert([
            'title' => 'Second Article',
            'status' => 'published',
            'views' => 50,
            'published_at' => '2026-01-02 12:00:00',
        ]);
        self::assertSame('2', $this->connection->lastInsertId());

        // Select specific columns, wildcard, and reset
        $projected = $this->connection->query()
            ->table('articles')
            ->select('id', 'title')
            ->orderBy('id', 'ASC')
            ->get();
        self::assertSame([
            ['id' => 1, 'title' => 'First Article'],
            ['id' => 2, 'title' => 'Second Article'],
        ], $projected);

        $wildcard = $this->connection->query()->table('articles')->select('*')->orderBy('id', 'ASC')->get();
        self::assertCount(2, $wildcard);
        self::assertArrayHasKey('status', $wildcard[0]);
        self::assertArrayHasKey('published_at', $wildcard[0]);

        $reset = $this->connection->query()->table('articles')->select('id')->select()->orderBy('id', 'ASC')->get();
        self::assertArrayHasKey('views', $reset[0]);

        // Update matching and non-matching rows
        $updated = $this->connection->query()
            ->table('articles')
            ->where('status', '=', 'draft')
            ->update([
                'status' => 'published',
                'views' => 25,
                'published_at' => '2026-01-03 09:00:00',
            ]);
        self::assertSame(1, $updated);

        $updatedNone = $this->connection->query()
            ->table('articles')
            ->where('status', '=', 'nonexistent')
            ->update(['views' => 999]);
        self::assertSame(0, $updatedNone);

        $firstRow = $this->connection->query()->table('articles')->where('id', '=', 1)->first();
        self::assertNotNull($firstRow);
        self::assertSame('published', $firstRow['status']);
        self::assertSame(25, $firstRow['views']);
        self::assertSame('2026-01-03 09:00:00', $firstRow['published_at']);

        // Delete matching and delete all
        $deleted = $this->connection->query()->table('articles')->where('id', '=', 2)->delete();
        self::assertSame(1, $deleted);
        self::assertSame(1, $this->connection->query()->table('articles')->count());

        $deletedRemaining = $this->connection->query()->table('articles')->delete();
        self::assertSame(1, $deletedRemaining);
        self::assertSame(0, $this->connection->query()->table('articles')->count());
    }

    public function testFilteringOperatorsNullSemanticsAndBooleanPrecedence(): void
    {
        $this->createArticlesTable();
        $this->seedArticles();

        // Equality, inequality, range comparisons
        $eq = $this->connection->query()->table('articles')->where('status', '=', 'published')->orderBy('id')->get();
        self::assertSame(['Alpha Guide', 'Gamma Guide'], array_column($eq, 'title'));

        $neq = $this->connection->query()->table('articles')->where('status', '!=', 'published')->orderBy('id')->get();
        self::assertSame(['Beta Draft', 'Delta Notes'], array_column($neq, 'title'));

        $lt = $this->connection->query()->table('articles')->where('views', '<', 50)->orderBy('views')->get();
        self::assertSame(['Beta Draft'], array_column($lt, 'title'));

        $lte = $this->connection->query()->table('articles')->where('views', '<=', 50)->orderBy('views')->get();
        self::assertSame(['Beta Draft', 'Delta Notes'], array_column($lte, 'title'));

        $gt = $this->connection->query()->table('articles')->where('views', '>', 100)->orderBy('views')->get();
        self::assertSame(['Gamma Guide'], array_column($gt, 'title'));

        $gte = $this->connection->query()->table('articles')->where('views', '>=', 100)->orderBy('views')->get();
        self::assertSame(['Alpha Guide', 'Gamma Guide'], array_column($gte, 'title'));

        // IN (non-empty and empty)
        $in = $this->connection->query()
            ->table('articles')
            ->where('status', 'in', ['draft', 'archived'])
            ->orderBy('id')
            ->get();
        self::assertSame(['Beta Draft', 'Delta Notes'], array_column($in, 'title'));

        self::assertSame(
            [],
            $this->connection->query()->table('articles')->where('id', 'IN', [])->get(),
        );

        // LIKE (prefix, suffix, contains, single-char wildcard, case-insensitive)
        $suffix = $this->connection->query()
            ->table('articles')
            ->where('title', 'LIKE', '%Guide')
            ->orderBy('views', 'DESC')
            ->get();
        self::assertSame(['Gamma Guide', 'Alpha Guide'], array_column($suffix, 'title'));

        $singleChar = $this->connection->query()
            ->table('articles')
            ->where('title', 'like', 'B_ta%')
            ->get();
        self::assertSame(['Beta Draft'], array_column($singleChar, 'title'));

        $caseInsensitive = $this->connection->query()
            ->table('articles')
            ->where('title', 'LIKE', '%delta%')
            ->get();
        self::assertSame(['Delta Notes'], array_column($caseInsensitive, 'title'));

        // IS NULL, IS NOT NULL, and SQL NULL semantics (NULL != 'x' must NOT match NULL rows)
        $nullRows = $this->connection->query()->table('articles')->where('published_at', 'IS NULL')->get();
        self::assertSame(['Beta Draft'], array_column($nullRows, 'title'));

        $nonNullRows = $this->connection->query()
            ->table('articles')
            ->where('published_at', 'IS NOT NULL')
            ->orderBy('id')
            ->get();
        self::assertSame(['Alpha Guide', 'Gamma Guide', 'Delta Notes'], array_column($nonNullRows, 'title'));

        $neqNullColumn = $this->connection->query()
            ->table('articles')
            ->where('published_at', '!=', '2026-01-01 10:00:00')
            ->orderBy('id')
            ->get();
        self::assertSame(['Gamma Guide', 'Delta Notes'], array_column($neqNullColumn, 'title'));

        $likeNullColumn = $this->connection->query()
            ->table('articles')
            ->where('published_at', 'LIKE', '%')
            ->orderBy('id')
            ->get();
        self::assertSame(['Alpha Guide', 'Gamma Guide', 'Delta Notes'], array_column($likeNullColumn, 'title'));

        // SQL precedence: AND binds tighter than OR:
        // (status = 'published' AND views > 200) OR (status = 'draft' AND views < 10)
        $precedence = $this->connection->query()
            ->table('articles')
            ->where('status', '=', 'published')
            ->andWhere('views', '>', 200)
            ->orWhere('status', '=', 'draft')
            ->andWhere('views', '<', 10)
            ->orderBy('id')
            ->get();
        self::assertSame(['Beta Draft', 'Gamma Guide'], array_column($precedence, 'title'));
    }

    public function testSortingPaginationFirstAndCount(): void
    {
        $this->createArticlesTable();
        $this->seedArticles();

        // Multi-column ORDER BY
        $multiSort = $this->connection->query()
            ->table('articles')
            ->orderBy('status', 'ASC')
            ->orderBy('views', 'DESC')
            ->get();
        self::assertSame(
            ['Delta Notes', 'Beta Draft', 'Gamma Guide', 'Alpha Guide'],
            array_column($multiSort, 'title'),
        );

        // ORDER BY on nullable column: NULLS FIRST in ASC, NULLS LAST in DESC
        $ascNulls = $this->connection->query()
            ->table('articles')
            ->orderBy('published_at', 'ASC')
            ->get();
        self::assertSame('Beta Draft', $ascNulls[0]['title']);

        $descNulls = $this->connection->query()
            ->table('articles')
            ->orderBy('published_at', 'DESC')
            ->get();
        self::assertSame('Beta Draft', $descNulls[3]['title']);

        // LIMIT + OFFSET
        $page = $this->connection->query()
            ->table('articles')
            ->orderBy('views', 'ASC')
            ->limit(2)
            ->offset(1)
            ->get();
        self::assertSame(['Delta Notes', 'Alpha Guide'], array_column($page, 'title'));

        // OFFSET without LIMIT
        $tail = $this->connection->query()
            ->table('articles')
            ->orderBy('views', 'ASC')
            ->offset(2)
            ->get();
        self::assertSame(['Alpha Guide', 'Gamma Guide'], array_column($tail, 'title'));

        // LIMIT 0
        self::assertSame(
            [],
            $this->connection->query()->table('articles')->limit(0)->get(),
        );

        // first() respects orderBy and offset, does not mutate builder limit, and handles empty / limit(0)
        $builder = $this->connection->query()
            ->table('articles')
            ->orderBy('views', 'DESC')
            ->limit(3);

        $first = $builder->first();
        self::assertNotNull($first);
        self::assertSame('Gamma Guide', $first['title']);
        self::assertCount(3, $builder->get());

        $second = $this->connection->query()
            ->table('articles')
            ->orderBy('views', 'DESC')
            ->offset(1)
            ->first();
        self::assertNotNull($second);
        self::assertSame('Alpha Guide', $second['title']);

        self::assertNull($this->connection->query()->table('articles')->limit(0)->first());
        self::assertNull(
            $this->connection->query()->table('articles')->where('status', '=', 'missing')->first(),
        );

        // count() respects WHERE and ignores ORDER BY / LIMIT / OFFSET
        $count = $this->connection->query()
            ->table('articles')
            ->where('views', '>=', 50)
            ->orderBy('views', 'DESC')
            ->limit(1)
            ->offset(2)
            ->count();
        self::assertSame(3, $count);
    }

    public function testUniqueConstraintViolationOnInsertAndUpdate(): void
    {
        $this->connection->schema()->createTable('members', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('email', ColumnType::String, length: 191);
            $table->column('tenant', ColumnType::String, length: 64);
            $table->column('handle', ColumnType::String, length: 64);
            $table->column('external_id', ColumnType::String, length: 64, nullable: true);
            $table->primaryKey('id');
            $table->uniqueIndex(['email'], 'uniq_members_email');
            $table->uniqueIndex(['tenant', 'handle'], 'uniq_members_tenant_handle');
            $table->uniqueIndex(['external_id'], 'uniq_members_external_id');
        });

        $this->connection->query()->table('members')->insert([
            'email' => 'alice@example.test',
            'tenant' => 'acme',
            'handle' => 'alice',
            'external_id' => null,
        ]);

        // Multiple NULLs in a unique column are permitted by SQL standard
        $this->connection->query()->table('members')->insert([
            'email' => 'bob@example.test',
            'tenant' => 'acme',
            'handle' => 'bob',
            'external_id' => null,
        ]);
        self::assertSame(2, $this->connection->query()->table('members')->count());

        // Single-column unique violation on INSERT
        try {
            $this->connection->query()->table('members')->insert([
                'email' => 'alice@example.test',
                'tenant' => 'acme',
                'handle' => 'alice2',
            ]);
            self::fail('Expected UniqueConstraintViolationException on duplicate email.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // Composite unique violation on INSERT
        try {
            $this->connection->query()->table('members')->insert([
                'email' => 'other@example.test',
                'tenant' => 'acme',
                'handle' => 'alice',
            ]);
            self::fail('Expected UniqueConstraintViolationException on duplicate composite key.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // Primary key violation on INSERT
        try {
            $this->connection->query()->table('members')->insert([
                'id' => 1,
                'email' => 'pk@example.test',
                'tenant' => 'acme',
                'handle' => 'pk_dup',
            ]);
            self::fail('Expected UniqueConstraintViolationException on duplicate primary key.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        // Unique violation on UPDATE must throw and remain atomic
        try {
            $this->connection->query()
                ->table('members')
                ->where('handle', '=', 'bob')
                ->update(['email' => 'alice@example.test']);
            self::fail('Expected UniqueConstraintViolationException on duplicate email update.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $bob = $this->connection->query()->table('members')->where('handle', '=', 'bob')->first();
        self::assertNotNull($bob);
        self::assertSame('bob@example.test', $bob['email']);
    }

    public function testForeignKeyEnforcementAndReferentialActionsParity(): void
    {
        $schema = $this->connection->schema();

        $schema->createTable('authors', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('name', ColumnType::String, length: 120);
            $table->primaryKey('id');
        });

        $schema->createTable('books_restrict', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('author_id', ColumnType::String, length: 64, nullable: true);
            $table->column('title', ColumnType::String, length: 120);
            $table->primaryKey('id');
            $table->foreignKey(['author_id'], 'authors', ['id'], 'fk_books_restrict_author', 'RESTRICT', 'RESTRICT');
        });

        $schema->createTable('books_no_action', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('author_id', ColumnType::String, length: 64);
            $table->primaryKey('id');
            $table->foreignKey(['author_id'], 'authors', ['id'], 'fk_books_no_action_author', 'NO ACTION', 'NO ACTION');
        });

        $schema->createTable('books_cascade', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('author_id', ColumnType::String, length: 64);
            $table->primaryKey('id');
            $table->foreignKey(['author_id'], 'authors', ['id'], 'fk_books_cascade_author', 'CASCADE', 'CASCADE');
        });

        $schema->createTable('books_set_null', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::String, length: 64);
            $table->column('author_id', ColumnType::String, length: 64, nullable: true);
            $table->primaryKey('id');
            $table->foreignKey(['author_id'], 'authors', ['id'], 'fk_books_set_null_author', 'SET NULL', 'SET NULL');
        });

        // 1. Orphan INSERT fails with QueryException
        try {
            $this->connection->query()->table('books_restrict')->insert([
                'id' => 'b-orphan',
                'author_id' => 'missing-author',
                'title' => 'Orphan',
            ]);
            self::fail('Expected QueryException on foreign key insert violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(0, $this->connection->query()->table('books_restrict')->count());

        // 2. NULL foreign key is permitted (SQL MATCH SIMPLE)
        $this->connection->query()->table('books_restrict')->insert([
            'id' => 'b-null',
            'author_id' => null,
            'title' => 'Unassigned',
        ]);
        self::assertSame(1, $this->connection->query()->table('books_restrict')->count());

        // Seed parent authors
        $this->connection->query()->table('authors')->insert(['id' => 'a-restrict', 'name' => 'Ada']);
        $this->connection->query()->table('authors')->insert(['id' => 'a-no-action', 'name' => 'Grace']);
        $this->connection->query()->table('authors')->insert(['id' => 'a-cascade', 'name' => 'Alan']);
        $this->connection->query()->table('authors')->insert(['id' => 'a-set-null', 'name' => 'Edsger']);
        $this->connection->query()->table('authors')->insert(['id' => 'a-other', 'name' => 'Donald']);

        $this->connection->query()->table('books_restrict')->insert([
            'id' => 'b-r1',
            'author_id' => 'a-restrict',
            'title' => 'Notes',
        ]);
        $this->connection->query()->table('books_no_action')->insert([
            'id' => 'b-n1',
            'author_id' => 'a-no-action',
        ]);
        $this->connection->query()->table('books_cascade')->insert([
            'id' => 'b-c1',
            'author_id' => 'a-cascade',
        ]);
        $this->connection->query()->table('books_cascade')->insert([
            'id' => 'b-c2',
            'author_id' => 'a-other',
        ]);
        $this->connection->query()->table('books_set_null')->insert([
            'id' => 'b-s1',
            'author_id' => 'a-set-null',
        ]);
        $this->connection->query()->table('books_set_null')->insert([
            'id' => 'b-s2',
            'author_id' => 'a-other',
        ]);

        // 3. Orphan UPDATE on child fails atomically
        try {
            $this->connection->query()
                ->table('books_restrict')
                ->where('id', '=', 'b-r1')
                ->update(['author_id' => 'missing-author']);
            self::fail('Expected QueryException on foreign key update violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        $bookR1 = $this->connection->query()->table('books_restrict')->where('id', '=', 'b-r1')->first();
        self::assertNotNull($bookR1);
        self::assertSame('a-restrict', $bookR1['author_id']);

        // Updating non-key column on a referenced parent succeeds
        self::assertSame(
            1,
            $this->connection->query()->table('authors')->where('id', '=', 'a-restrict')->update(['name' => 'Ada Lovelace']),
        );

        // 4. ON DELETE RESTRICT & NO ACTION prevent deleting referenced parent
        try {
            $this->connection->query()->table('authors')->where('id', '=', 'a-restrict')->delete();
            self::fail('Expected QueryException on ON DELETE RESTRICT.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        self::assertNotNull($this->connection->query()->table('authors')->where('id', '=', 'a-restrict')->first());

        try {
            $this->connection->query()->table('authors')->where('id', '=', 'a-no-action')->delete();
            self::fail('Expected QueryException on ON DELETE NO ACTION.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        self::assertNotNull($this->connection->query()->table('authors')->where('id', '=', 'a-no-action')->first());

        // 5. ON UPDATE RESTRICT & NO ACTION prevent updating referenced parent key
        try {
            $this->connection->query()->table('authors')->where('id', '=', 'a-restrict')->update(['id' => 'a-restrict-2']);
            self::fail('Expected QueryException on ON UPDATE RESTRICT.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        self::assertNotNull($this->connection->query()->table('authors')->where('id', '=', 'a-restrict')->first());

        try {
            $this->connection->query()->table('authors')->where('id', '=', 'a-no-action')->update(['id' => 'a-no-action-2']);
            self::fail('Expected QueryException on ON UPDATE NO ACTION.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        self::assertNotNull($this->connection->query()->table('authors')->where('id', '=', 'a-no-action')->first());

        // 6. ON UPDATE CASCADE propagates new key to referencing child only
        self::assertSame(
            1,
            $this->connection->query()->table('authors')->where('id', '=', 'a-cascade')->update(['id' => 'a-cascade-2']),
        );
        $bookC1 = $this->connection->query()->table('books_cascade')->where('id', '=', 'b-c1')->first();
        $bookC2 = $this->connection->query()->table('books_cascade')->where('id', '=', 'b-c2')->first();
        self::assertNotNull($bookC1);
        self::assertNotNull($bookC2);
        self::assertSame('a-cascade-2', $bookC1['author_id']);
        self::assertSame('a-other', $bookC2['author_id']);

        // 7. ON DELETE CASCADE removes referencing child rows only
        self::assertSame(
            1,
            $this->connection->query()->table('authors')->where('id', '=', 'a-cascade-2')->delete(),
        );
        self::assertNull($this->connection->query()->table('books_cascade')->where('id', '=', 'b-c1')->first());
        self::assertNotNull($this->connection->query()->table('books_cascade')->where('id', '=', 'b-c2')->first());

        // 8. ON UPDATE SET NULL clears referencing child FK column only
        self::assertSame(
            1,
            $this->connection->query()->table('authors')->where('id', '=', 'a-set-null')->update(['id' => 'a-set-null-2']),
        );
        $bookS1 = $this->connection->query()->table('books_set_null')->where('id', '=', 'b-s1')->first();
        $bookS2 = $this->connection->query()->table('books_set_null')->where('id', '=', 'b-s2')->first();
        self::assertNotNull($bookS1);
        self::assertNotNull($bookS2);
        self::assertNull($bookS1['author_id']);
        self::assertSame('a-other', $bookS2['author_id']);

        // Re-link b-s1 to a-set-null-2 and verify ON DELETE SET NULL
        $this->connection->query()->table('books_set_null')->where('id', '=', 'b-s1')->update(['author_id' => 'a-set-null-2']);
        self::assertSame(
            1,
            $this->connection->query()->table('authors')->where('id', '=', 'a-set-null-2')->delete(),
        );
        $bookS1AfterDelete = $this->connection->query()->table('books_set_null')->where('id', '=', 'b-s1')->first();
        $bookS2AfterDelete = $this->connection->query()->table('books_set_null')->where('id', '=', 'b-s2')->first();
        self::assertNotNull($bookS1AfterDelete);
        self::assertNull($bookS1AfterDelete['author_id']);
        self::assertNotNull($bookS2AfterDelete);
        self::assertSame('a-other', $bookS2AfterDelete['author_id']);

        // Clean teardown: children before parent
        $schema->dropTableIfExists('books_restrict');
        $schema->dropTableIfExists('books_no_action');
        $schema->dropTableIfExists('books_cascade');
        $schema->dropTableIfExists('books_set_null');
        $schema->dropTableIfExists('authors');
    }

    public function testInvalidOperatorsIdentifiersAndArgumentsThrowQueryOrSchemaException(): void
    {
        $this->createArticlesTable();

        foreach (['<>', 'REGEXP', '= 1 OR 1=1 --', 'NOT IN', ''] as $operator) {
            try {
                $this->connection->query()->table('articles')->where('title', $operator, 'x');
                self::fail('Expected QueryException for disallowed operator: ' . $operator);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $invalidQueryCalls = [
            'unsafe table' => fn(): mixed => $this->connection->query()->table('articles; DROP TABLE articles'),
            'unsafe select column' => fn(): mixed => $this->connection->query()->table('articles')->select('bad col'),
            'unsafe where column' => fn(): mixed => $this->connection->query()->table('articles')->where('bad col', '=', 1),
            'IS NULL with value' => fn(): mixed => $this->connection->query()->table('articles')->where('published_at', 'IS NULL', 'val'),
            'IN with non-array' => fn(): mixed => $this->connection->query()->table('articles')->where('id', 'IN', 'not-array'),
            'IN with non-scalar element' => fn(): mixed => $this->connection->query()->table('articles')->where('id', 'IN', [1, ['nested']]),
            'equals with null' => fn(): mixed => $this->connection->query()->table('articles')->where('id', '=', null),
            'invalid orderBy direction' => fn(): mixed => $this->connection->query()->table('articles')->orderBy('id', 'RANDOM'),
            'negative limit' => fn(): mixed => $this->connection->query()->table('articles')->limit(-1),
            'negative offset' => fn(): mixed => $this->connection->query()->table('articles')->offset(-1),
            'get without table' => fn(): mixed => $this->connection->query()->get(),
            'first without table' => fn(): mixed => $this->connection->query()->first(),
            'count without table' => fn(): mixed => $this->connection->query()->count(),
            'insert without table' => fn(): mixed => $this->connection->query()->insert(['title' => 'x']),
            'update without table' => fn(): mixed => $this->connection->query()->update(['title' => 'x']),
            'delete without table' => fn(): mixed => $this->connection->query()->delete(),
            'empty insert' => fn(): mixed => $this->connection->query()->table('articles')->insert([]),
            'empty update' => fn(): mixed => $this->connection->query()->table('articles')->update([]),
            'non-scalar insert value' => fn(): mixed => $this->connection->query()->table('articles')->insert(['title' => new stdClass()]),
            'non-scalar update value' => fn(): mixed => $this->connection->query()->table('articles')->update(['title' => ['nested']]),
            'missing table' => fn(): mixed => $this->connection->query()->table('missing_table')->get(),
            'missing insert column' => fn(): mixed => $this->connection->query()->table('articles')->insert(['missing_col' => 1]),
            'missing update column' => fn(): mixed => $this->connection->query()->table('articles')->update(['missing_col' => 1]),
        ];

        foreach ($invalidQueryCalls as $label => $call) {
            try {
                $call();
                self::fail('Expected QueryException for: ' . $label);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $this->connection->schema()->hasTable('users; DROP TABLE users');
            self::fail('Expected SchemaException for unsafe table identifier.');
        } catch (SchemaException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testTransactionCommitAndRollbackSemantics(): void
    {
        $this->connection->schema()->createTable('ledger', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('entry', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });

        self::assertFalse($this->connection->inTransaction());

        // transactional() commits on success and returns callback result
        $result = $this->connection->transactional(static function (ConnectionInterface $conn): string {
            self::assertTrue($conn->inTransaction());
            $conn->query()->table('ledger')->insert(['entry' => 'committed']);

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // transactional() rolls back on Throwable and rethrows original exception
        try {
            $this->connection->transactional(static function (ConnectionInterface $conn): void {
                $conn->query()->table('ledger')->insert(['entry' => 'aborted']);

                throw new RuntimeException('abort transaction');
            });
        } catch (RuntimeException $e) {
            self::assertSame('abort transaction', $e->getMessage());
        }

        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->query()->table('ledger')->count());

        // Manual beginTransaction + commit
        $this->connection->beginTransaction();
        self::assertTrue($this->connection->inTransaction());
        $this->connection->query()->table('ledger')->insert(['entry' => 'manual_commit']);
        $this->connection->commit();
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(2, $this->connection->query()->table('ledger')->count());

        // Manual beginTransaction + rollback
        $this->connection->beginTransaction();
        $this->connection->query()->table('ledger')->insert(['entry' => 'manual_rollback']);
        self::assertSame(3, $this->connection->query()->table('ledger')->count());
        $this->connection->rollback();
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(2, $this->connection->query()->table('ledger')->count());

        // commit() and rollback() outside an active transaction throw TransactionException
        try {
            $this->connection->commit();
            self::fail('Expected TransactionException on commit outside transaction.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->connection->rollback();
            self::fail('Expected TransactionException on rollback outside transaction.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testMigrationTrackerWorksEndToEnd(): void
    {
        $tracker = new MigrationTracker($this->connection);

        $tracker->ensureSchema();
        $tracker->ensureSchema();
        self::assertTrue($this->connection->schema()->hasTable(MigrationTracker::DEFAULT_TABLE));

        self::assertFalse($tracker->hasRun('core', '0001_init'));
        self::assertSame([], $tracker->appliedVersions('core'));

        $tracker->markRun('core', '0002_second');
        $tracker->markRun('user', '0001_users');
        $tracker->markRun('core', '0001_first');

        self::assertTrue($tracker->hasRun('core', '0002_second'));
        self::assertTrue($tracker->hasRun('core', '0001_first'));
        self::assertTrue($tracker->hasRun('user', '0001_users'));
        self::assertFalse($tracker->hasRun('user', '0002_second'));

        // Chronological order by insertion (id ASC), not lexicographical
        self::assertSame(['0002_second', '0001_first'], $tracker->appliedVersions('core'));
        self::assertSame(['0001_users'], $tracker->appliedVersions('user'));

        $this->expectException(UniqueConstraintViolationException::class);
        $tracker->markRun('core', '0002_second');
    }

    public function testAfterCommitExecutesImmediatelyOutsideTransactionAndDoesNotQueueIntoLaterTransactions(): void
    {
        $recorder = new class {
            /** @var list<string> */
            private array $events = [];

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };

        $this->connection->afterCommit(static function () use ($recorder): void {
            $recorder->record('immediate');
        });
        $recorder->record('before-next-tx');

        $this->connection->beginTransaction();
        $this->connection->commit();
        $recorder->record('after-next-tx');

        self::assertSame(['immediate', 'before-next-tx', 'after-next-tx'], $recorder->events());
    }

    public function testAfterCommitDefersExecutionInFifoOrderAndDiscardsOnRollback(): void
    {
        $this->connection->schema()->createTable('events', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('name', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });

        $recorder = new class {
            /** @var list<string> */
            private array $events = [];

            public ?bool $inTxDuringCallback = null;

            public ?int $committedCountSeenInCallback = null;

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };

        $this->connection->beginTransaction();
        $this->connection->query()->table('events')->insert(['name' => 'created']);

        $this->connection->afterCommit(function () use ($recorder): void {
            $recorder->inTxDuringCallback = $this->connection->inTransaction();
            $recorder->committedCountSeenInCallback = $this->connection->query()->table('events')->count();
            $recorder->record('first');
        });
        $this->connection->afterCommit(static function () use ($recorder): void {
            $recorder->record('second');
        });
        $recorder->record('before-commit');

        $this->connection->commit();

        self::assertSame(['before-commit', 'first', 'second'], $recorder->events());
        self::assertFalse($recorder->inTxDuringCallback);
        self::assertSame(1, $recorder->committedCountSeenInCallback);

        // Rollback discards all queued callbacks and subsequent commit does not fire them
        $rolledBackRecorder = new class {
            /** @var list<string> */
            private array $events = [];

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };

        $this->connection->beginTransaction();
        $this->connection->query()->table('events')->insert(['name' => 'rolled_back']);
        $this->connection->afterCommit(static function () use ($rolledBackRecorder): void {
            $rolledBackRecorder->record('rolled-back-1');
        });
        $this->connection->afterCommit(static function () use ($rolledBackRecorder): void {
            $rolledBackRecorder->record('rolled-back-2');
        });
        $this->connection->rollback();
        $rolledBackRecorder->record('after-rollback');

        $this->connection->beginTransaction();
        $this->connection->commit();
        $rolledBackRecorder->record('after-next-commit');

        self::assertSame(['after-rollback', 'after-next-commit'], $rolledBackRecorder->events());
        self::assertSame(1, $this->connection->query()->table('events')->count());
    }

    public function testAfterCommitNestedTransactionalAndSavepointSemantics(): void
    {
        $recorder = new class {
            /** @var list<string> */
            private array $events = [];

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };

        // 1. Both outer and inner succeed: all wait for outermost commit in FIFO order
        $this->connection->transactional(static function (ConnectionInterface $outer) use ($recorder): void {
            $outer->afterCommit(static function () use ($recorder): void {
                $recorder->record('outer-before');
            });

            $outer->transactional(static function (ConnectionInterface $inner) use ($recorder): void {
                $inner->afterCommit(static function () use ($recorder): void {
                    $recorder->record('inner');
                });
            });

            $recorder->record('after-inner-commit');

            $outer->afterCommit(static function () use ($recorder): void {
                $recorder->record('outer-after');
            });
        });

        self::assertSame(['after-inner-commit', 'outer-before', 'inner', 'outer-after'], $recorder->events());

        // 2. Inner succeeds, outer rolls back: both outer and inner callbacks are discarded
        $outerRollbackRecorder = new class {
            /** @var list<string> */
            private array $events = [];

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };
        $caughtOuter = null;

        try {
            $this->connection->transactional(static function (ConnectionInterface $outer) use ($outerRollbackRecorder): void {
                $outer->afterCommit(static function () use ($outerRollbackRecorder): void {
                    $outerRollbackRecorder->record('outer');
                });

                $outer->transactional(static function (ConnectionInterface $inner) use ($outerRollbackRecorder): void {
                    $inner->afterCommit(static function () use ($outerRollbackRecorder): void {
                        $outerRollbackRecorder->record('inner');
                    });
                });

                throw new RuntimeException('outer failure');
            });
        } catch (RuntimeException $e) {
            $caughtOuter = $e;
        }

        self::assertInstanceOf(RuntimeException::class, $caughtOuter);
        self::assertSame('outer failure', $caughtOuter->getMessage());
        self::assertSame([], $outerRollbackRecorder->events());

        // 3. Inner throws and is caught by outer (savepoint rollback), outer commits:
        //    inner callbacks discarded, outer callbacks execute in FIFO order
        $savepointRecorder = new class {
            /** @var list<string> */
            private array $events = [];

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };

        $this->connection->transactional(static function (ConnectionInterface $outer) use ($savepointRecorder): void {
            $outer->afterCommit(static function () use ($savepointRecorder): void {
                $savepointRecorder->record('outer-before');
            });

            try {
                $outer->transactional(static function (ConnectionInterface $inner) use ($savepointRecorder): void {
                    $inner->afterCommit(static function () use ($savepointRecorder): void {
                        $savepointRecorder->record('inner-rolled-back');
                    });

                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException) {
                // Handled by outer transaction
            }

            $outer->afterCommit(static function () use ($savepointRecorder): void {
                $savepointRecorder->record('outer-after');
            });
        });

        self::assertSame(['outer-before', 'outer-after'], $savepointRecorder->events());
    }

    public function testAfterCommitReentrancyAndExceptionSafety(): void
    {
        $this->connection->schema()->createTable('audit_log', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('event', ColumnType::String, length: 64);
            $table->primaryKey('id');
        });

        // 1. Re-entrancy: registering inside afterCommit executes immediately, or defers if a new transaction is opened
        $reentrantRecorder = new class {
            /** @var list<string> */
            private array $events = [];

            public function record(string $event): void
            {
                $this->events[] = $event;
            }

            /** @return list<string> */
            public function events(): array
            {
                return $this->events;
            }
        };

        $this->connection->transactional(static function (ConnectionInterface $conn) use ($reentrantRecorder): void {
            $conn->afterCommit(static function () use ($conn, $reentrantRecorder): void {
                $reentrantRecorder->record('cb1');

                $conn->afterCommit(static function () use ($reentrantRecorder): void {
                    $reentrantRecorder->record('cb2-immediate');
                });

                $conn->transactional(static function (ConnectionInterface $nested) use ($reentrantRecorder): void {
                    $nested->afterCommit(static function () use ($reentrantRecorder): void {
                        $reentrantRecorder->record('cb3-new-tx');
                    });
                    $reentrantRecorder->record('during-new-tx');
                });

                try {
                    $conn->transactional(static function (ConnectionInterface $nested) use ($reentrantRecorder): void {
                        $nested->afterCommit(static function () use ($reentrantRecorder): void {
                            $reentrantRecorder->record('cb4-rolled-back');
                        });

                        throw new RuntimeException('abort nested reentrant tx');
                    });
                } catch (RuntimeException) {
                    // Expected rollback of inner re-entrant transaction
                }
            });
        });

        self::assertSame(['cb1', 'cb2-immediate', 'during-new-tx', 'cb3-new-tx'], $reentrantRecorder->events());

        // 2. Exception safety: queue is drained before invoking callbacks
        $exceptionRecorder = new class {
            private int $firstCalls = 0;

            private int $secondCalls = 0;

            public function hitFirst(): void
            {
                $this->firstCalls++;
            }

            public function hitSecond(): void
            {
                $this->secondCalls++;
            }

            public function firstCalls(): int
            {
                return $this->firstCalls;
            }

            public function secondCalls(): int
            {
                return $this->secondCalls;
            }
        };
        $caught = null;

        try {
            $this->connection->transactional(static function (ConnectionInterface $conn) use ($exceptionRecorder): void {
                $conn->query()->table('audit_log')->insert(['event' => 'persisted']);

                $conn->afterCommit(static function () use ($exceptionRecorder): void {
                    $exceptionRecorder->hitFirst();

                    throw new RuntimeException('callback exploded');
                });
                $conn->afterCommit(static function () use ($exceptionRecorder): void {
                    $exceptionRecorder->hitSecond();
                });
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(RuntimeException::class, $caught);
        self::assertSame('callback exploded', $caught->getMessage());
        self::assertSame(1, $exceptionRecorder->firstCalls());
        self::assertSame(0, $exceptionRecorder->secondCalls());
        self::assertFalse($this->connection->inTransaction());
        self::assertSame(1, $this->connection->query()->table('audit_log')->count());

        // Subsequent unrelated transaction must NOT re-fire stale callbacks
        $this->connection->transactional(static function (ConnectionInterface $conn): void {
            $conn->query()->table('audit_log')->insert(['event' => 'second']);
        });

        self::assertSame(1, $exceptionRecorder->firstCalls());
        self::assertSame(0, $exceptionRecorder->secondCalls());
        self::assertSame(2, $this->connection->query()->table('audit_log')->count());
    }

    private function createArticlesTable(): void
    {
        $this->connection->schema()->createTable('articles', static function (TableBlueprint $table): void {
            $table->column('id', ColumnType::Integer, autoIncrement: true);
            $table->column('title', ColumnType::String, length: 120);
            $table->column('status', ColumnType::String, length: 32);
            $table->column('views', ColumnType::Integer);
            $table->column('published_at', ColumnType::DateTime, nullable: true);
            $table->primaryKey('id');
        });
    }

    private function seedArticles(): void
    {
        $rows = [
            [
                'title' => 'Alpha Guide',
                'status' => 'published',
                'views' => 100,
                'published_at' => '2026-01-01 10:00:00',
            ],
            [
                'title' => 'Beta Draft',
                'status' => 'draft',
                'views' => 5,
                'published_at' => null,
            ],
            [
                'title' => 'Gamma Guide',
                'status' => 'published',
                'views' => 250,
                'published_at' => '2026-01-02 10:00:00',
            ],
            [
                'title' => 'Delta Notes',
                'status' => 'archived',
                'views' => 50,
                'published_at' => '2026-01-03 10:00:00',
            ],
        ];

        foreach ($rows as $row) {
            $this->connection->query()->table('articles')->insert($row);
        }
    }
}
