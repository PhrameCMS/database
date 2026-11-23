<?php

declare(strict_types=1);

namespace Phrame\Database\Tests\Exception;

use Phrame\Database\Exception\DatabaseException;
use Phrame\Database\Exception\QueryException;
use Phrame\Database\Exception\SchemaException;
use Phrame\Database\Exception\TransactionException;
use Phrame\Database\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExceptionsTest extends TestCase
{
    public function testExceptionHierarchy(): void
    {
        $previous = new RuntimeException('root cause');

        $database = new DatabaseException('db error', 100, $previous);
        self::assertInstanceOf(RuntimeException::class, $database);
        self::assertSame('db error', $database->getMessage());
        self::assertSame(100, $database->getCode());
        self::assertSame($previous, $database->getPrevious());

        $query = new QueryException('query error', 101, $previous);
        self::assertInstanceOf(DatabaseException::class, $query);
        self::assertSame('query error', $query->getMessage());
        self::assertSame(101, $query->getCode());
        self::assertSame($previous, $query->getPrevious());

        $schema = new SchemaException('schema error', 102, $previous);
        self::assertInstanceOf(DatabaseException::class, $schema);
        self::assertSame('schema error', $schema->getMessage());
        self::assertSame(102, $schema->getCode());
        self::assertSame($previous, $schema->getPrevious());

        $transaction = new TransactionException('tx error', 103, $previous);
        self::assertInstanceOf(DatabaseException::class, $transaction);
        self::assertSame('tx error', $transaction->getMessage());
        self::assertSame(103, $transaction->getCode());
        self::assertSame($previous, $transaction->getPrevious());

        $unique = new UniqueConstraintViolationException('duplicate key', 104, $previous);
        self::assertInstanceOf(DatabaseException::class, $unique);
        self::assertSame('duplicate key', $unique->getMessage());
        self::assertSame(104, $unique->getCode());
        self::assertSame($previous, $unique->getPrevious());
    }
}
