<?php

declare(strict_types=1);

namespace Phrame\Database\Contract;

use Phrame\Database\Exception\DatabaseException;
use Phrame\Database\Exception\QueryException;
use Phrame\Database\Exception\TransactionException;
use Phrame\Database\Exception\UniqueConstraintViolationException;
use Throwable;

interface ConnectionInterface
{
    /**
     * Returns the normalized driver identifier (e.g. "sqlite", "pgsql", "mysql", "memory").
     */
    public function driverName(): string;

    /**
     * Executes a parameterized SELECT query and returns all matching rows.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     * @throws QueryException
     */
    public function select(string $sql, array $params = []): array;

    /**
     * Executes a parameterized INSERT, UPDATE, or DELETE statement and returns affected rows.
     *
     * @param array<int|string, mixed> $params
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Returns the ID of the last inserted row or sequence value.
     *
     * @throws DatabaseException
     */
    public function lastInsertId(?string $name = null): string;

    /**
     * @throws TransactionException
     */
    public function beginTransaction(): void;

    /**
     * @throws TransactionException
     */
    public function commit(): void;

    /**
     * @throws TransactionException
     */
    public function rollback(): void;

    public function inTransaction(): bool;

    /**
     * Executes a callback inside a transaction, committing on return or rolling back on Throwable.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     * @throws Throwable
     */
    public function transactional(callable $callback): mixed;

    public function query(): QueryBuilderInterface;

    public function schema(): SchemaBuilderInterface;
}
