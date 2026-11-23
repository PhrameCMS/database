<?php

declare(strict_types=1);

namespace PhrameCms\Database\Contract;

use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;

interface QueryBuilderInterface
{
    /**
     * @throws QueryException
     */
    public function table(string $table): self;

    /**
     * @throws QueryException
     */
    public function select(string ...$columns): self;

    /**
     * Adds a parameterized filter predicate (operators: =, !=, <, <=, >, >=, IN, LIKE, IS NULL, IS NOT NULL).
     *
     * @throws QueryException
     */
    public function where(string $column, string $operator, mixed $value = null): self;

    /**
     * Adds a parameterized AND filter predicate.
     *
     * @throws QueryException
     */
    public function andWhere(string $column, string $operator, mixed $value = null): self;

    /**
     * Adds a parameterized OR filter predicate.
     *
     * @throws QueryException
     */
    public function orWhere(string $column, string $operator, mixed $value = null): self;

    /**
     * Adds an ORDER BY clause (direction: "ASC" or "DESC").
     *
     * @throws QueryException
     */
    public function orderBy(string $column, string $direction = 'ASC'): self;

    /**
     * @throws QueryException
     */
    public function limit(?int $limit): self;

    /**
     * @throws QueryException
     */
    public function offset(?int $offset): self;

    /**
     * Executes the SELECT query and returns all matching rows.
     *
     * @return list<array<string, mixed>>
     * @throws QueryException
     */
    public function get(): array;

    /**
     * Executes the SELECT query and returns the first matching row or null.
     *
     * @return array<string, mixed>|null
     * @throws QueryException
     */
    public function first(): ?array;

    /**
     * Returns the number of rows matching the current query predicates.
     *
     * @throws QueryException
     */
    public function count(): int;

    /**
     * Inserts a single row with parameterized column values and returns affected rows.
     *
     * @param array<string, mixed> $values
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function insert(array $values): int;

    /**
     * Updates matching rows with parameterized column values and returns affected rows.
     *
     * @param array<string, mixed> $values
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function update(array $values): int;

    /**
     * Deletes matching rows and returns affected rows.
     *
     * @throws QueryException
     */
    public function delete(): int;
}
