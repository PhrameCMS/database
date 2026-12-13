<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\IdentifierValidator;

final class DbalQueryBuilder implements QueryBuilderInterface
{
    /** @var list<string> */
    private const array ALLOWED_OPERATORS = [
        '=',
        '!=',
        '<',
        '<=',
        '>',
        '>=',
        'IN',
        'LIKE',
        'IS NULL',
        'IS NOT NULL',
    ];

    private ?string $table = null;

    /** @var list<string> */
    private array $columns = [];

    /**
     * @var list<array{
     *     boolean: 'AND'|'OR',
     *     column: string,
     *     operator: string,
     *     value: scalar|list<scalar>|null,
     * }>
     */
    private array $wheres = [];

    /** @var list<array{column: string, direction: 'ASC'|'DESC'}> */
    private array $orderBy = [];

    private ?int $limit = null;

    private ?int $offset = null;

    /**
     * @param ?Closure(): AbstractPlatform $platformResolver Optional platform resolver for connection-failure logging and credential redaction.
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly Connection $dbal,
        private readonly ?Closure $platformResolver = null,
    ) {}

    /**
     * @throws QueryException
     */
    public function table(string $table): self
    {
        self::assertValidIdentifier($table, 'table');
        $this->table = $table;

        return $this;
    }

    /**
     * @throws QueryException
     */
    public function select(string ...$columns): self
    {
        if ($columns === []) {
            $this->columns = [];

            return $this;
        }

        $validated = [];
        foreach ($columns as $column) {
            if ($column !== '*') {
                self::assertValidIdentifier($column, 'column');
            }

            $validated[] = $column;
        }

        $this->columns = $validated;

        return $this;
    }

    /**
     * @throws QueryException
     */
    public function where(string $column, string $operator, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, $operator, $value);
    }

    /**
     * @throws QueryException
     */
    public function andWhere(string $column, string $operator, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, $operator, $value);
    }

    /**
     * @throws QueryException
     */
    public function orWhere(string $column, string $operator, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, $operator, $value);
    }

    /**
     * @throws QueryException
     */
    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        self::assertValidIdentifier($column, 'column');

        $normalizedDirection = strtoupper(trim($direction));

        if ($normalizedDirection !== 'ASC' && $normalizedDirection !== 'DESC') {
            throw new QueryException(sprintf(
                'Invalid ORDER BY direction "%s". Allowed directions: ASC, DESC.',
                $direction,
            ));
        }

        $this->orderBy[] = [
            'column' => $column,
            'direction' => $normalizedDirection,
        ];

        return $this;
    }

    /**
     * @throws QueryException
     */
    public function limit(?int $limit): self
    {
        if ($limit !== null && $limit < 0) {
            throw new QueryException(sprintf('LIMIT must be a non-negative integer or null, got %d.', $limit));
        }

        $this->limit = $limit;

        return $this;
    }

    /**
     * @throws QueryException
     */
    public function offset(?int $offset): self
    {
        if ($offset !== null && $offset < 0) {
            throw new QueryException(sprintf('OFFSET must be a non-negative integer or null, got %d.', $offset));
        }

        $this->offset = $offset;

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     * @throws QueryException
     */
    public function get(): array
    {
        [$sql, $params] = $this->compileSelect($this->limit);

        return $this->connection->select($sql, $params);
    }

    /**
     * @return array<string, mixed>|null
     * @throws QueryException
     */
    public function first(): ?array
    {
        $effectiveLimit = $this->limit === 0 ? 0 : 1;
        [$sql, $params] = $this->compileSelect($effectiveLimit);
        $rows = $this->connection->select($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * @throws QueryException
     */
    public function count(): int
    {
        $table = $this->requireTable('COUNT');
        $platform = $this->platform();
        $sql = sprintf('SELECT COUNT(*) AS aggregate_count FROM %s', $platform->quoteSingleIdentifier($table));
        [$whereSql, $params] = $this->compileWhere($platform);

        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }

        $rows = $this->connection->select($sql, $params);
        $rawCount = $rows[0]['aggregate_count'] ?? 0;

        if (!is_int($rawCount) && !is_numeric($rawCount)) {
            throw new QueryException(sprintf(
                'Unexpected COUNT(*) result of type "%s".',
                get_debug_type($rawCount),
            ));
        }

        return (int) $rawCount;
    }

    /**
     * @param array<string, mixed> $values
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function insert(array $values): int
    {
        $table = $this->requireTable('INSERT');

        if ($values === []) {
            throw new QueryException('INSERT requires at least one column value.');
        }

        $platform = $this->platform();
        $quotedColumns = [];
        $placeholders = [];
        $params = [];

        foreach ($values as $column => $value) {
            self::assertValidIdentifier($column, 'column');
            self::assertBindableValue($value, $column);

            $quotedColumns[] = $platform->quoteSingleIdentifier($column);
            $placeholders[] = '?';
            $params[] = $value;
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $platform->quoteSingleIdentifier($table),
            implode(', ', $quotedColumns),
            implode(', ', $placeholders),
        );

        return $this->connection->execute($sql, $params);
    }

    /**
     * @param array<string, mixed> $values
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function update(array $values): int
    {
        $table = $this->requireTable('UPDATE');

        if ($values === []) {
            throw new QueryException('UPDATE requires at least one column value.');
        }

        $platform = $this->platform();
        $assignments = [];
        $params = [];

        foreach ($values as $column => $value) {
            self::assertValidIdentifier($column, 'column');
            self::assertBindableValue($value, $column);

            $assignments[] = $platform->quoteSingleIdentifier($column) . ' = ?';
            $params[] = $value;
        }

        $sql = sprintf(
            'UPDATE %s SET %s',
            $platform->quoteSingleIdentifier($table),
            implode(', ', $assignments),
        );

        [$whereSql, $whereParams] = $this->compileWhere($platform);
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
            $params = [...$params, ...$whereParams];
        }

        return $this->connection->execute($sql, $params);
    }

    /**
     * @throws QueryException
     */
    public function delete(): int
    {
        $table = $this->requireTable('DELETE');
        $platform = $this->platform();
        $sql = sprintf('DELETE FROM %s', $platform->quoteSingleIdentifier($table));
        [$whereSql, $params] = $this->compileWhere($platform);

        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }

        return $this->connection->execute($sql, $params);
    }

    /**
     * @param 'AND'|'OR' $boolean
     * @throws QueryException
     */
    private function addWhere(string $boolean, string $column, string $operator, mixed $value): self
    {
        self::assertValidIdentifier($column, 'column');

        $normalizedOperator = strtoupper(trim($operator));

        if (!in_array($normalizedOperator, self::ALLOWED_OPERATORS, true)) {
            throw new QueryException(sprintf(
                'Disallowed comparison operator "%s". Allowed operators: %s.',
                $operator,
                implode(', ', self::ALLOWED_OPERATORS),
            ));
        }

        if ($normalizedOperator === 'IS NULL' || $normalizedOperator === 'IS NOT NULL') {
            if ($value !== null) {
                throw new QueryException(sprintf(
                    'Operator "%s" does not accept a value.',
                    $normalizedOperator,
                ));
            }

            $storedValue = null;
        } elseif ($normalizedOperator === 'IN') {
            if (!is_array($value)) {
                throw new QueryException(sprintf(
                    'Operator "IN" requires an array value, got "%s".',
                    get_debug_type($value),
                ));
            }

            $storedValue = [];
            foreach ($value as $item) {
                if (!is_scalar($item)) {
                    throw new QueryException(sprintf(
                        'Operator "IN" requires scalar array elements, got "%s".',
                        get_debug_type($item),
                    ));
                }

                $storedValue[] = $item;
            }
        } else {
            if (!is_scalar($value)) {
                throw new QueryException(sprintf(
                    'Operator "%s" requires a non-null scalar value, got "%s". Use IS NULL / IS NOT NULL for null checks.',
                    $normalizedOperator,
                    get_debug_type($value),
                ));
            }

            $storedValue = $value;
        }

        $this->wheres[] = [
            'boolean' => $boolean,
            'column' => $column,
            'operator' => $normalizedOperator,
            'value' => $storedValue,
        ];

        return $this;
    }

    /**
     * @return array{string, list<mixed>}
     * @throws QueryException
     */
    private function compileSelect(?int $limit): array
    {
        $table = $this->requireTable('SELECT');
        $platform = $this->platform();

        if ($this->columns === []) {
            $projection = '*';
        } else {
            $quoted = [];
            foreach ($this->columns as $column) {
                $quoted[] = $column === '*' ? '*' : $platform->quoteSingleIdentifier($column);
            }

            $projection = implode(', ', $quoted);
        }

        $sql = sprintf('SELECT %s FROM %s', $projection, $platform->quoteSingleIdentifier($table));

        [$whereSql, $params] = $this->compileWhere($platform);
        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }

        if ($this->orderBy !== []) {
            $isPostgres = $platform instanceof PostgreSQLPlatform;
            $orderParts = [];
            foreach ($this->orderBy as $clause) {
                $nullsClause = '';
                if ($isPostgres) {
                    $nullsClause = $clause['direction'] === 'ASC' ? ' NULLS FIRST' : ' NULLS LAST';
                }

                $orderParts[] = sprintf(
                    '%s %s%s',
                    $platform->quoteSingleIdentifier($clause['column']),
                    $clause['direction'],
                    $nullsClause,
                );
            }

            $sql .= ' ORDER BY ' . implode(', ', $orderParts);
        }

        if ($limit !== null || $this->offset !== null) {
            try {
                $sql = $platform->modifyLimitQuery($sql, $limit, $this->offset ?? 0);
            } catch (DbalException $e) {
                throw new QueryException($e->getMessage(), (int) $e->getCode(), $e);
            }
        }

        return [$sql, $params];
    }

    /**
     * @return array{string, list<mixed>}
     */
    private function compileWhere(AbstractPlatform $platform): array
    {
        if ($this->wheres === []) {
            return ['', []];
        }

        $fragments = [];
        $params = [];

        foreach ($this->wheres as $index => $condition) {
            $prefix = $index === 0 ? '' : $condition['boolean'] . ' ';
            $quotedColumn = $platform->quoteSingleIdentifier($condition['column']);
            $operator = $condition['operator'];

            if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                $fragments[] = sprintf('%s%s %s', $prefix, $quotedColumn, $operator);
                continue;
            }

            if ($operator === 'IN') {
                /** @var list<scalar> $items */
                $items = $condition['value'];

                if ($items === []) {
                    $fragments[] = $prefix . '1 = 0';
                    continue;
                }

                $placeholders = implode(', ', array_fill(0, count($items), '?'));
                $fragments[] = sprintf('%s%s IN (%s)', $prefix, $quotedColumn, $placeholders);
                foreach ($items as $item) {
                    $params[] = $item;
                }

                continue;
            }

            if ($operator === 'LIKE' && $platform instanceof PostgreSQLPlatform) {
                $fragments[] = sprintf('%sCAST(%s AS TEXT) ILIKE ?', $prefix, $quotedColumn);
                $params[] = $condition['value'];

                continue;
            }

            $fragments[] = sprintf('%s%s %s ?', $prefix, $quotedColumn, $operator);
            $params[] = $condition['value'];
        }

        return [implode(' ', $fragments), $params];
    }

    /**
     * @throws QueryException
     */
    private function requireTable(string $operation): string
    {
        if ($this->table === null) {
            throw new QueryException(sprintf('No table specified for %s query.', $operation));
        }

        return $this->table;
    }

    /**
     * @throws QueryException
     */
    private function platform(): AbstractPlatform
    {
        if ($this->platformResolver !== null) {
            return ($this->platformResolver)();
        }

        try {
            return $this->dbal->getDatabasePlatform();
        } catch (DbalException $e) {
            throw new QueryException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws QueryException
     */
    private static function assertValidIdentifier(string $identifier, string $kind): void
    {
        if (!IdentifierValidator::isValid($identifier)) {
            throw new QueryException(sprintf(
                'Invalid %s identifier "%s". Identifiers must match [A-Za-z_][A-Za-z0-9_]* and be 1-%d characters.',
                $kind,
                $identifier,
                IdentifierValidator::MAX_LENGTH,
            ));
        }
    }

    /**
     * @throws QueryException
     */
    private static function assertBindableValue(mixed $value, string $column): void
    {
        if ($value !== null && !is_scalar($value)) {
            throw new QueryException(sprintf(
                'Column "%s" value must be scalar or null, got "%s".',
                $column,
                get_debug_type($value),
            ));
        }
    }
}
