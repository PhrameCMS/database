<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\DbalQueryBuilder;
use PhrameCms\Database\Exception\QueryException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DbalQueryBuilderTest extends TestCase
{
    public function testCompilesCompoundSelectAcrossSqlitePostgresAndMysqlPlatforms(): void
    {
        $platforms = [
            'sqlite' => [new SQLitePlatform(), '"'],
            'pgsql' => [new PostgreSQLPlatform(), '"'],
            'mysql' => [new MySQL80Platform(), '`'],
        ];

        foreach ($platforms as [$platform, $quote]) {
            $capturedSql = '';
            $capturedParams = [];

            $connection = $this->createMock(ConnectionInterface::class);
            $connection->expects(self::once())
                ->method('select')
                ->willReturnCallback(static function (string $sql, array $params) use (&$capturedSql, &$capturedParams): array {
                    $capturedSql = $sql;
                    $capturedParams = $params;

                    return [['id' => 1]];
                });

            $builder = $this->createBuilder($connection, $platform);

            $rows = $builder
                ->table('articles')
                ->select('id', 'title')
                ->where('status', '=', 'published')
                ->andWhere('views', '>=', 10)
                ->andWhere('category_id', 'in', [1, 2, 3])
                ->andWhere('title', 'like', '%phrame%')
                ->andWhere('deleted_at', 'is null')
                ->orWhere('featured_at', 'is not null')
                ->orderBy('views', 'desc')
                ->orderBy('id', 'asc')
                ->limit(15)
                ->offset(5)
                ->get();

            self::assertSame([['id' => 1]], $rows);
            self::assertStringContainsString(
                sprintf('SELECT %1$sid%1$s, %1$stitle%1$s FROM %1$sarticles%1$s', $quote),
                $capturedSql,
            );
            $expectedLike = $platform instanceof PostgreSQLPlatform
                ? 'CAST("title" AS TEXT) ILIKE ?'
                : sprintf('%1$stitle%1$s LIKE ?', $quote);
            $expectedOrderBy = $platform instanceof PostgreSQLPlatform
                ? 'ORDER BY "views" DESC NULLS LAST, "id" ASC NULLS FIRST'
                : sprintf('ORDER BY %1$sviews%1$s DESC, %1$sid%1$s ASC', $quote);

            self::assertStringContainsString(
                sprintf(
                    'WHERE %1$sstatus%1$s = ? AND %1$sviews%1$s >= ? AND %1$scategory_id%1$s IN (?, ?, ?) AND %2$s AND %1$sdeleted_at%1$s IS NULL OR %1$sfeatured_at%1$s IS NOT NULL',
                    $quote,
                    $expectedLike,
                ),
                $capturedSql,
            );
            self::assertStringContainsString($expectedOrderBy, $capturedSql);
            self::assertStringContainsString('LIMIT 15 OFFSET 5', $capturedSql);
            self::assertSame(['published', 10, 1, 2, 3, '%phrame%'], $capturedParams);
        }
    }

    public function testSelectSupportsDefaultWildcardExplicitWildcardAndReset(): void
    {
        $executedSql = [];
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('select')->willReturnCallback(static function (string $sql) use (&$executedSql): array {
            $executedSql[] = $sql;

            return [];
        });

        $builder = $this->createBuilder($connection, new SQLitePlatform())->table('items');
        $builder->get();
        $builder->select('*')->get();
        $builder->select('id')->select()->get();

        self::assertSame([
            'SELECT * FROM "items"',
            'SELECT * FROM "items"',
            'SELECT * FROM "items"',
        ], $executedSql);
    }

    public function testEmptyInArrayCompilesToAlwaysFalsePredicate(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::once())
            ->method('select')
            ->with('SELECT * FROM "users" WHERE 1 = 0', [])
            ->willReturn([]);

        $this->createBuilder($connection, new SQLitePlatform())
            ->table('users')
            ->where('id', 'IN', [])
            ->get();
    }

    public function testFirstDoesNotMutateBuilderLimitAndRespectsZeroLimit(): void
    {
        $captured = [];
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('select')->willReturnCallback(static function (string $sql) use (&$captured): array {
            $captured[] = $sql;

            return [['id' => 10]];
        });

        $builder = $this->createBuilder($connection, new SQLitePlatform())
            ->table('users')
            ->limit(25);

        self::assertSame(['id' => 10], $builder->first());
        $builder->get();
        $builder->limit(0)->first();

        self::assertSame('SELECT * FROM "users" LIMIT 1', $captured[0]);
        self::assertSame('SELECT * FROM "users" LIMIT 25', $captured[1]);
        self::assertSame('SELECT * FROM "users" LIMIT 0', $captured[2]);
    }

    public function testFirstReturnsNullWhenNoRowsFound(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('select')->willReturn([]);

        self::assertNull(
            $this->createBuilder($connection, new SQLitePlatform())->table('users')->first(),
        );
    }

    public function testCountOmitsOrderByLimitAndOffsetAndHandlesNumericTypes(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::once())
            ->method('select')
            ->with('SELECT COUNT(*) AS aggregate_count FROM "users" WHERE "active" = ?', [true])
            ->willReturn([['aggregate_count' => '7']]);

        $count = $this->createBuilder($connection, new SQLitePlatform())
            ->table('users')
            ->where('active', '=', true)
            ->orderBy('id', 'DESC')
            ->limit(10)
            ->offset(20)
            ->count();

        self::assertSame(7, $count);
    }

    public function testCountRejectsNonNumericResult(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('select')->willReturn([['aggregate_count' => 'not-a-number']]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unexpected COUNT(*) result');

        $this->createBuilder($connection, new SQLitePlatform())->table('users')->count();
    }

    public function testInsertUpdateAndDeleteCompileParameterizedStatements(): void
    {
        $calls = [];
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('execute')->willReturnCallback(static function (string $sql, array $params) use (&$calls): int {
            $calls[] = [$sql, $params];

            return 1;
        });

        $platform = new SQLitePlatform();

        self::assertSame(
            1,
            $this->createBuilder($connection, $platform)
                ->table('users')
                ->insert(['name' => 'Alice', 'bio' => null, 'active' => true]),
        );

        self::assertSame(
            1,
            $this->createBuilder($connection, $platform)
                ->table('users')
                ->where('id', '=', 5)
                ->update(['name' => 'Bob', 'bio' => null]),
        );

        self::assertSame(
            1,
            $this->createBuilder($connection, $platform)
                ->table('users')
                ->where('id', '=', 5)
                ->delete(),
        );

        self::assertSame(
            1,
            $this->createBuilder($connection, $platform)
                ->table('users')
                ->delete(),
        );

        self::assertSame([
            ['INSERT INTO "users" ("name", "bio", "active") VALUES (?, ?, ?)', ['Alice', null, true]],
            ['UPDATE "users" SET "name" = ?, "bio" = ? WHERE "id" = ?', ['Bob', null, 5]],
            ['DELETE FROM "users" WHERE "id" = ?', [5]],
            ['DELETE FROM "users"', []],
        ], $calls);
    }

    public function testOffsetWithoutLimitUsesPlatformLimitModifier(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects(self::once())
            ->method('select')
            ->with('SELECT * FROM "users" LIMIT -1 OFFSET 3', [])
            ->willReturn([]);

        $this->createBuilder($connection, new SQLitePlatform())
            ->table('users')
            ->offset(3)
            ->get();
    }

    public function testRejectsDisallowedOperators(): void
    {
        $builder = $this->createBuilder(self::createStub(ConnectionInterface::class), new SQLitePlatform())
            ->table('users');

        foreach (['<>', 'REGEXP', '= 1 OR 1=1 --', 'NOT IN', 'ILIKE', ''] as $operator) {
            try {
                $builder->where('name', $operator, 'x');
                self::fail('Expected QueryException for operator: ' . $operator);
            } catch (QueryException $e) {
                self::assertStringContainsString('Disallowed comparison operator', $e->getMessage());
            }
        }
    }

    public function testRejectsInvalidOperatorValues(): void
    {
        $builder = $this->createBuilder(self::createStub(ConnectionInterface::class), new SQLitePlatform())
            ->table('users');

        try {
            $builder->where('deleted_at', 'IS NULL', 'unexpected');
            self::fail('Expected QueryException for IS NULL with value.');
        } catch (QueryException $e) {
            self::assertStringContainsString('does not accept a value', $e->getMessage());
        }

        try {
            $builder->where('id', 'IN', 'not-an-array');
            self::fail('Expected QueryException for IN with non-array.');
        } catch (QueryException $e) {
            self::assertStringContainsString('requires an array value', $e->getMessage());
        }

        try {
            $builder->where('id', 'IN', [1, ['nested']]);
            self::fail('Expected QueryException for IN with non-scalar element.');
        } catch (QueryException $e) {
            self::assertStringContainsString('requires scalar array elements', $e->getMessage());
        }

        try {
            $builder->where('id', '=', null);
            self::fail('Expected QueryException for = with null.');
        } catch (QueryException $e) {
            self::assertStringContainsString('requires a non-null scalar value', $e->getMessage());
        }
    }

    public function testRejectsUnsafeIdentifiersAndInvalidClauses(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $platform = new SQLitePlatform();

        $unsafeNames = ['users; DROP TABLE users', 'a.b', '1invalid', '', 'col"name', 'col name'];
        foreach ($unsafeNames as $unsafe) {
            try {
                $this->createBuilder($connection, $platform)->table($unsafe);
                self::fail('Expected QueryException for table: ' . $unsafe);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->createBuilder($connection, $platform)->table('users')->select($unsafe);
                self::fail('Expected QueryException for select column: ' . $unsafe);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->createBuilder($connection, $platform)->table('users')->where($unsafe, '=', 1);
                self::fail('Expected QueryException for where column: ' . $unsafe);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->createBuilder($connection, $platform)->table('users')->orderBy($unsafe);
                self::fail('Expected QueryException for orderBy column: ' . $unsafe);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->createBuilder($connection, $platform)->table('users')->insert([$unsafe => 1]);
                self::fail('Expected QueryException for insert column: ' . $unsafe);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->createBuilder($connection, $platform)->table('users')->update([$unsafe => 1]);
                self::fail('Expected QueryException for update column: ' . $unsafe);
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->orderBy('id', 'RANDOM');
            self::fail('Expected QueryException for invalid order direction.');
        } catch (QueryException $e) {
            self::assertStringContainsString('Invalid ORDER BY direction', $e->getMessage());
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->limit(-1);
            self::fail('Expected QueryException for negative limit.');
        } catch (QueryException $e) {
            self::assertStringContainsString('LIMIT must be a non-negative', $e->getMessage());
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->offset(-1);
            self::fail('Expected QueryException for negative offset.');
        } catch (QueryException $e) {
            self::assertStringContainsString('OFFSET must be a non-negative', $e->getMessage());
        }
    }

    public function testRejectsMissingTableEmptyMutationsAndNonScalarValues(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $platform = new SQLitePlatform();

        foreach ([
            static fn(DbalQueryBuilder $qb): mixed => $qb->get(),
            static fn(DbalQueryBuilder $qb): mixed => $qb->first(),
            static fn(DbalQueryBuilder $qb): mixed => $qb->count(),
            static fn(DbalQueryBuilder $qb): mixed => $qb->insert(['a' => 1]),
            static fn(DbalQueryBuilder $qb): mixed => $qb->update(['a' => 1]),
            static fn(DbalQueryBuilder $qb): mixed => $qb->delete(),
        ] as $call) {
            try {
                $call($this->createBuilder($connection, $platform));
                self::fail('Expected QueryException when table is not set.');
            } catch (QueryException $e) {
                self::assertStringContainsString('No table specified', $e->getMessage());
            }
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->insert([]);
            self::fail('Expected QueryException for empty insert.');
        } catch (QueryException $e) {
            self::assertStringContainsString('INSERT requires at least one column value', $e->getMessage());
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->update([]);
            self::fail('Expected QueryException for empty update.');
        } catch (QueryException $e) {
            self::assertStringContainsString('UPDATE requires at least one column value', $e->getMessage());
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->insert(['meta' => new stdClass()]);
            self::fail('Expected QueryException for non-scalar insert value.');
        } catch (QueryException $e) {
            self::assertStringContainsString('must be scalar or null', $e->getMessage());
        }

        try {
            $this->createBuilder($connection, $platform)->table('users')->update(['meta' => ['nested']]);
            self::fail('Expected QueryException for non-scalar update value.');
        } catch (QueryException $e) {
            self::assertStringContainsString('must be scalar or null', $e->getMessage());
        }
    }

    public function testTranslatesDbalPlatformExceptionToQueryException(): void
    {
        $dbal = self::createStub(Connection::class);
        $driverException = new class ('platform unavailable') extends AbstractException {};
        $dbal->method('getDatabasePlatform')->willThrowException(
            new DriverException($driverException, new Query('', [], [])),
        );

        $builder = new DbalQueryBuilder(self::createStub(ConnectionInterface::class), $dbal);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('platform unavailable');

        $builder->table('users')->get();
    }

    private function createBuilder(ConnectionInterface $connection, AbstractPlatform $platform): DbalQueryBuilder
    {
        $dbal = self::createStub(Connection::class);
        $dbal->method('getDatabasePlatform')->willReturn($platform);

        return new DbalQueryBuilder($connection, $dbal);
    }
}
