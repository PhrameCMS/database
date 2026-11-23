<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\IdentifierValidator;

/**
 * @phpstan-import-type RowData from InMemoryStore
 */
final class InMemoryQueryBuilder implements QueryBuilderInterface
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

    public function __construct(
        private readonly InMemoryStore $store,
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
        return $this->executeSelect($this->limit);
    }

    /**
     * @return array<string, mixed>|null
     * @throws QueryException
     */
    public function first(): ?array
    {
        $effectiveLimit = $this->limit === 0 ? 0 : 1;
        $rows = $this->executeSelect($effectiveLimit);

        return $rows[0] ?? null;
    }

    /**
     * @throws QueryException
     */
    public function count(): int
    {
        $table = $this->requireTable('COUNT');
        $predicate = $this->compilePredicate($table);
        $count = 0;

        foreach ($this->store->rows($table) as $row) {
            if ($predicate($row)) {
                $count++;
            }
        }

        return $count;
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

        /** @var array<string, string|int|float|bool|null> $validated */
        $validated = [];
        foreach ($values as $column => $value) {
            self::assertValidIdentifier($column, 'column');
            $validated[$column] = self::assertBindableValue($value, $column);
        }

        return $this->store->insert($table, $validated);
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

        /** @var array<string, string|int|float|bool|null> $validated */
        $validated = [];
        foreach ($values as $column => $value) {
            self::assertValidIdentifier($column, 'column');
            $validated[$column] = self::assertBindableValue($value, $column);
        }

        $predicate = $this->compilePredicate($table);

        return $this->store->update($table, $validated, $predicate);
    }

    /**
     * @throws QueryException
     */
    public function delete(): int
    {
        $table = $this->requireTable('DELETE');
        $predicate = $this->compilePredicate($table);

        return $this->store->delete($table, $predicate);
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
     * @return list<array<string, mixed>>
     * @throws QueryException
     */
    private function executeSelect(?int $limit): array
    {
        $table = $this->requireTable('SELECT');
        $this->store->requireTable($table);

        // Validate projection columns against schema even when no rows exist.
        /** @var list<string> $resolvedProjection */
        $resolvedProjection = [];
        foreach ($this->columns as $column) {
            if ($column === '*') {
                $resolvedProjection[] = '*';
            } else {
                $resolvedProjection[] = $this->store->requireColumn($table, $column);
            }
        }

        // Validate ORDER BY columns against schema even when no rows exist.
        /** @var list<array{column: string, direction: 'ASC'|'DESC'}> $resolvedOrderBy */
        $resolvedOrderBy = [];
        foreach ($this->orderBy as $clause) {
            $resolvedOrderBy[] = [
                'column' => $this->store->requireColumn($table, $clause['column']),
                'direction' => $clause['direction'],
            ];
        }

        $predicate = $this->compilePredicate($table);

        $matched = [];
        foreach ($this->store->rows($table) as $row) {
            if ($predicate($row)) {
                $matched[] = $row;
            }
        }

        if ($resolvedOrderBy !== []) {
            usort($matched, static function (array $a, array $b) use ($resolvedOrderBy): int {
                foreach ($resolvedOrderBy as $clause) {
                    $cmp = self::compareNullableValues(
                        $a[$clause['column']] ?? null,
                        $b[$clause['column']] ?? null,
                    );

                    if ($cmp !== 0) {
                        return $clause['direction'] === 'DESC' ? -$cmp : $cmp;
                    }
                }

                return 0;
            });
        }

        if ($limit !== null || $this->offset !== null) {
            $matched = array_slice($matched, $this->offset ?? 0, $limit);
        }

        if ($resolvedProjection === []) {
            return $matched;
        }

        $projected = [];
        foreach ($matched as $row) {
            $item = [];
            foreach ($resolvedProjection as $column) {
                if ($column === '*') {
                    foreach ($row as $colName => $colValue) {
                        $item[$colName] = $colValue;
                    }
                } else {
                    $item[$column] = $row[$column] ?? null;
                }
            }

            $projected[] = $item;
        }

        return $projected;
    }

    /**
     * Compiles WHERE clauses with SQL precedence (AND binds tighter than OR).
     *
     * @return callable(RowData): bool
     * @throws QueryException
     */
    private function compilePredicate(string $table): callable
    {
        $this->store->requireTable($table);

        if ($this->wheres === []) {
            return static fn(array $row): bool => true;
        }

        /**
         * @var list<list<array{
         *     column: string,
         *     operator: string,
         *     value: scalar|list<scalar>|null,
         * }>> $orGroups
         */
        $orGroups = [];
        $currentAndGroup = [];

        foreach ($this->wheres as $index => $condition) {
            $resolved = [
                'column' => $this->store->requireColumn($table, $condition['column']),
                'operator' => $condition['operator'],
                'value' => $condition['value'],
            ];

            if ($index > 0 && $condition['boolean'] === 'OR') {
                $orGroups[] = $currentAndGroup;
                $currentAndGroup = [$resolved];
            } else {
                $currentAndGroup[] = $resolved;
            }
        }

        $orGroups[] = $currentAndGroup;

        return static function (array $row) use ($orGroups): bool {
            foreach ($orGroups as $andGroup) {
                $groupMatched = true;
                foreach ($andGroup as $condition) {
                    /** @var string|int|float|bool|null $rowValue */
                    $rowValue = $row[$condition['column']] ?? null;

                    if (!self::evaluateCondition(
                        $rowValue,
                        $condition['operator'],
                        $condition['value'],
                    )) {
                        $groupMatched = false;
                        break;
                    }
                }

                if ($groupMatched) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * @param string|int|float|bool|null $rowValue
     * @param scalar|list<scalar>|null $expected
     */
    private static function evaluateCondition(
        string|int|float|bool|null $rowValue,
        string $operator,
        mixed $expected,
    ): bool {
        if ($operator === 'IS NULL') {
            return $rowValue === null;
        }

        if ($operator === 'IS NOT NULL') {
            return $rowValue !== null;
        }

        // SQL three-valued logic: comparing NULL with any value operator evaluates to UNKNOWN (falsy).
        if ($rowValue === null) {
            return false;
        }

        if ($operator === 'IN') {
            /** @var list<scalar> $items */
            $items = $expected;
            foreach ($items as $item) {
                if (self::compareScalarValues($rowValue, $item) === 0) {
                    return true;
                }
            }

            return false;
        }

        if ($operator === 'LIKE') {
            /** @var scalar $pattern */
            $pattern = $expected;

            return self::matchesLike(self::scalarToString($rowValue), self::scalarToString($pattern));
        }

        /** @var scalar $scalarExpected */
        $scalarExpected = $expected;
        $cmp = self::compareScalarValues($rowValue, $scalarExpected);

        return match ($operator) {
            '=' => $cmp === 0,
            '!=' => $cmp !== 0,
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            '>' => $cmp > 0,
            '>=' => $cmp >= 0,
            default => false,
        };
    }

    private static function compareNullableValues(
        string|int|float|bool|null $left,
        string|int|float|bool|null $right,
    ): int {
        if ($left === null && $right === null) {
            return 0;
        }

        if ($left === null) {
            return -1;
        }

        if ($right === null) {
            return 1;
        }

        return self::compareScalarValues($left, $right);
    }

    private static function compareScalarValues(
        string|int|float|bool $left,
        string|int|float|bool $right,
    ): int {
        $normLeft = is_bool($left) ? ($left ? 1 : 0) : $left;
        $normRight = is_bool($right) ? ($right ? 1 : 0) : $right;

        if ((is_int($normLeft) || is_float($normLeft)) && (is_int($normRight) || is_float($normRight))) {
            return $normLeft <=> $normRight;
        }

        return strcmp((string) $normLeft, (string) $normRight);
    }

    private static function scalarToString(string|int|float|bool $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    private static function matchesLike(string $subject, string $pattern): bool
    {
        $parts = preg_split('/([%_])/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        assert(is_array($parts));

        $regex = '/\A';
        foreach ($parts as $part) {
            $regex .= match ($part) {
                '%' => '.*',
                '_' => '.',
                default => preg_quote($part, '/'),
            };
        }

        $regex .= '\z/isu';

        return preg_match($regex, $subject) === 1;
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
     * @return string|int|float|bool|null
     * @throws QueryException
     */
    private static function assertBindableValue(mixed $value, string $column): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw new QueryException(sprintf(
            'Column "%s" value must be scalar or null, got "%s".',
            $column,
            get_debug_type($value),
        ));
    }
}
