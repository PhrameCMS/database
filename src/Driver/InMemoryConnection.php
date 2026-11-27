<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\TransactionException;
use Throwable;

final class InMemoryConnection implements ConnectionInterface
{
    private readonly InMemoryStore $store;

    /** @var list<list<callable(): void>> */
    private array $afterCommitScopes = [];

    public function __construct()
    {
        $this->store = new InMemoryStore();
    }

    public function driverName(): string
    {
        return 'memory';
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     * @throws QueryException
     */
    public function select(string $sql, array $params = []): array
    {
        throw new QueryException('Raw SQL select() is not supported by InMemoryConnection; use query() instead.');
    }

    /**
     * @param array<int|string, mixed> $params
     * @throws QueryException
     */
    public function execute(string $sql, array $params = []): int
    {
        throw new QueryException('Raw SQL execute() is not supported by InMemoryConnection; use query() or schema() instead.');
    }

    /**
     * @throws DatabaseException
     */
    public function lastInsertId(?string $name = null): string
    {
        return $this->store->lastInsertId();
    }

    /**
     * @throws TransactionException
     */
    public function beginTransaction(): void
    {
        $this->store->beginTransaction();
        $this->afterCommitScopes[] = [];
    }

    /**
     * @throws TransactionException
     */
    public function commit(): void
    {
        $this->store->commit();

        $committed = array_pop($this->afterCommitScopes);
        if ($committed !== null) {
            $parentIndex = array_key_last($this->afterCommitScopes);
            if ($parentIndex !== null) {
                foreach ($committed as $callback) {
                    $this->afterCommitScopes[$parentIndex][] = $callback;
                }
            } else {
                foreach ($committed as $callback) {
                    $callback();
                }
            }
        }
    }

    /**
     * @throws TransactionException
     */
    public function rollback(): void
    {
        $this->store->rollback();
        array_pop($this->afterCommitScopes);
    }

    public function inTransaction(): bool
    {
        return $this->store->inTransaction();
    }

    /**
     * @template T
     * @param callable(self): T $callback
     * @return T
     * @throws Throwable
     */
    public function transactional(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (Throwable $e) {
            if ($this->inTransaction()) {
                $this->rollback();
            }

            throw $e;
        }
    }

    /**
     * @param callable(): void $callback
     */
    public function afterCommit(callable $callback): void
    {
        if (!$this->inTransaction()) {
            $callback();
        } else {
            $topIndex = array_key_last($this->afterCommitScopes);
            if ($topIndex !== null) {
                $this->afterCommitScopes[$topIndex][] = $callback;
            }
        }
    }

    public function query(): QueryBuilderInterface
    {
        return new InMemoryQueryBuilder($this->store);
    }

    public function schema(): SchemaBuilderInterface
    {
        return new InMemorySchemaBuilder($this->store);
    }
}
