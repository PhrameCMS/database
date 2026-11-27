<?php

declare(strict_types=1);

namespace PhrameCms\Database\Contract;

use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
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

    /**
     * Register a callback to execute after the current outermost transaction commits,
     * or immediately if no transaction is active.
     *
     * - When `inTransaction()` is `false`, `$callback` executes immediately.
     * - When `inTransaction()` is `true`, `$callback` is queued and executed in FIFO
     *   registration order after the outermost transaction successfully commits.
     * - If the transaction rolls back, all queued callbacks in that scope are discarded
     *   and never executed.
     * - Callbacks registered from inside an `afterCommit` callback execute immediately
     *   (since the transaction has already committed) unless that callback opens a
     *   new transaction.
     * - The callback queue is drained before invoking callbacks so an exception thrown
     *   by a callback cannot cause already-committed callbacks to re-fire on later
     *   transactions.
     *
     * @param callable(): void $callback
     */
    public function afterCommit(callable $callback): void;

    public function query(): QueryBuilderInterface;

    public function schema(): SchemaBuilderInterface;
}
