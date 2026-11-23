<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\QueryException;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Exception\TransactionException;
use PhrameCms\Database\Exception\UniqueConstraintViolationException;
use PhrameCms\Database\Schema\ColumnDefinition;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\ForeignKeyDefinition;
use PhrameCms\Database\Schema\IndexDefinition;
use PhrameCms\Database\Schema\TableBlueprint;

/**
 * @internal Pure-PHP table, row, constraint, and transactional snapshot store backing InMemoryConnection.
 *
 * @phpstan-type TableSchema array{
 *     name: string,
 *     columns: array<string, ColumnDefinition>,
 *     primaryKey: list<string>,
 *     indexes: array<string, IndexDefinition>,
 *     foreignKeys: array<string, ForeignKeyDefinition>,
 *     nextAutoIncrement: int,
 *     nextRowId: int,
 * }
 * @phpstan-type RowData array<string, string|int|float|bool|null>
 */
final class InMemoryStore
{
    /** @var array<string, TableSchema> */
    private array $tables = [];

    /** @var array<string, list<RowData>> */
    private array $rows = [];

    private ?string $lastInsertId = null;

    /**
     * @var list<array{
     *     tables: array<string, TableSchema>,
     *     rows: array<string, list<RowData>>,
     *     lastInsertId: ?string,
     * }>
     */
    private array $snapshots = [];

    public function beginTransaction(): void
    {
        $this->snapshots[] = [
            'tables' => $this->tables,
            'rows' => $this->rows,
            'lastInsertId' => $this->lastInsertId,
        ];
    }

    /**
     * @throws TransactionException
     */
    public function commit(): void
    {
        if ($this->snapshots === []) {
            throw new TransactionException('There is no active transaction to commit.');
        }

        array_pop($this->snapshots);
    }

    /**
     * @throws TransactionException
     */
    public function rollback(): void
    {
        if ($this->snapshots === []) {
            throw new TransactionException('There is no active transaction to roll back.');
        }

        $snapshot = array_pop($this->snapshots);
        $this->tables = $snapshot['tables'];
        $this->rows = $snapshot['rows'];
        $this->lastInsertId = $snapshot['lastInsertId'];
    }

    public function inTransaction(): bool
    {
        return $this->snapshots !== [];
    }

    /**
     * @throws DatabaseException
     */
    public function lastInsertId(): string
    {
        if ($this->lastInsertId === null) {
            throw new DatabaseException('No last insert ID is available.');
        }

        return $this->lastInsertId;
    }

    public function hasTable(string $name): bool
    {
        return isset($this->tables[strtolower($name)]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        $key = strtolower($table);
        if (!isset($this->tables[$key])) {
            return false;
        }

        return self::findColumnName($this->tables[$key]['columns'], $column) !== null;
    }

    /**
     * @throws SchemaException
     */
    public function createTable(TableBlueprint $blueprint): void
    {
        $tableName = $blueprint->tableName();
        $key = strtolower($tableName);

        if (isset($this->tables[$key])) {
            throw new SchemaException(sprintf('Table "%s" already exists.', $tableName));
        }

        /** @var array<string, ColumnDefinition> $columns */
        $columns = [];
        foreach ($blueprint->columns() as $column) {
            if (self::findColumnName($columns, $column->name) !== null) {
                throw new SchemaException(sprintf(
                    'Column "%s" is already defined on table "%s".',
                    $column->name,
                    $tableName,
                ));
            }

            $columns[$column->name] = $column;
        }

        $primaryKey = self::resolveColumnReferences($columns, $blueprint->primaryKeyColumns(), $tableName, 'primary key');
        foreach ($primaryKey as $pkColumn) {
            if ($columns[$pkColumn]->nullable) {
                throw new SchemaException(sprintf(
                    'Primary key column "%s" on table "%s" cannot be nullable.',
                    $pkColumn,
                    $tableName,
                ));
            }
        }

        /** @var array<string, IndexDefinition> $indexes */
        $indexes = [];
        foreach ($blueprint->indexes() as $index) {
            $resolvedCols = self::resolveColumnReferences($columns, $index->columns, $tableName, sprintf('index "%s"', $index->name));
            $indexes[strtolower($index->name)] = new IndexDefinition(
                name: $index->name,
                columns: $resolvedCols,
                unique: $index->unique,
            );
        }

        /** @var array<string, ForeignKeyDefinition> $foreignKeys */
        $foreignKeys = [];
        foreach ($blueprint->foreignKeys() as $foreignKey) {
            $resolvedCols = self::resolveColumnReferences($columns, $foreignKey->columns, $tableName, sprintf('foreign key "%s"', $foreignKey->name));
            $foreignKeys[strtolower($foreignKey->name)] = new ForeignKeyDefinition(
                name: $foreignKey->name,
                columns: $resolvedCols,
                referencedTable: $foreignKey->referencedTable,
                referencedColumns: $foreignKey->referencedColumns,
                onDelete: $foreignKey->onDelete,
                onUpdate: $foreignKey->onUpdate,
            );
        }

        $this->tables[$key] = [
            'name' => $tableName,
            'columns' => $columns,
            'primaryKey' => $primaryKey,
            'indexes' => $indexes,
            'foreignKeys' => $foreignKeys,
            'nextAutoIncrement' => 1,
            'nextRowId' => 1,
        ];
        $this->rows[$key] = [];
    }

    /**
     * @throws SchemaException
     */
    public function alterTable(TableBlueprint $blueprint): void
    {
        $tableName = $blueprint->tableName();
        $key = strtolower($tableName);

        if (!isset($this->tables[$key])) {
            throw new SchemaException(sprintf('Table "%s" does not exist.', $tableName));
        }

        $schema = $this->tables[$key];
        $rows = $this->rows[$key];

        // 1. Drop columns and any dangling non-PK indexes / foreign keys referencing them.
        $droppedCanonical = [];
        foreach ($blueprint->droppedColumns() as $droppedColumn) {
            $canonical = self::findColumnName($schema['columns'], $droppedColumn);
            if ($canonical === null) {
                throw new SchemaException(sprintf(
                    'Cannot drop non-existent column "%s" on table "%s".',
                    $droppedColumn,
                    $schema['name'],
                ));
            }

            if (in_array($canonical, $schema['primaryKey'], true)) {
                throw new SchemaException(sprintf(
                    'Cannot drop primary key column "%s" on table "%s".',
                    $canonical,
                    $schema['name'],
                ));
            }

            $droppedCanonical[$canonical] = true;
            unset($schema['columns'][$canonical]);
        }

        if ($droppedCanonical !== []) {
            foreach ($schema['indexes'] as $indexKey => $existingIndex) {
                foreach ($existingIndex->columns as $indexedCol) {
                    if (isset($droppedCanonical[$indexedCol])) {
                        unset($schema['indexes'][$indexKey]);
                        break;
                    }
                }
            }

            foreach ($schema['foreignKeys'] as $fkKey => $existingFk) {
                foreach ($existingFk->columns as $fkCol) {
                    if (isset($droppedCanonical[$fkCol])) {
                        unset($schema['foreignKeys'][$fkKey]);
                        break;
                    }
                }
            }

            foreach ($rows as $rowIndex => $row) {
                foreach ($droppedCanonical as $droppedName => $_flag) {
                    unset($row[$droppedName]);
                }

                $rows[$rowIndex] = $row;
            }
        }

        // 2. Add new columns and backfill existing rows.
        foreach ($blueprint->columns() as $column) {
            if (self::findColumnName($schema['columns'], $column->name) !== null) {
                throw new SchemaException(sprintf(
                    'Column "%s" already exists on table "%s".',
                    $column->name,
                    $schema['name'],
                ));
            }

            $schema['columns'][$column->name] = $column;

            if ($rows !== []) {
                if (!$column->hasDefault && !$column->nullable) {
                    throw new SchemaException(sprintf(
                        'Cannot add non-nullable column "%s" without a default value to non-empty table "%s".',
                        $column->name,
                        $schema['name'],
                    ));
                }

                $fillValue = $column->hasDefault ? self::coerceColumnValue($column, $column->default) : null;
                foreach ($rows as $rowIndex => $row) {
                    $row[$column->name] = $fillValue;
                    $rows[$rowIndex] = $row;
                }
            }
        }

        // 3. Update primary key if specified.
        $newPrimaryKey = $blueprint->primaryKeyColumns();
        if ($newPrimaryKey !== []) {
            $resolvedPk = self::resolveColumnReferences($schema['columns'], $newPrimaryKey, $schema['name'], 'primary key');
            foreach ($resolvedPk as $pkCol) {
                if ($schema['columns'][$pkCol]->nullable) {
                    throw new SchemaException(sprintf(
                        'Primary key column "%s" on table "%s" cannot be nullable.',
                        $pkCol,
                        $schema['name'],
                    ));
                }
            }

            $schema['primaryKey'] = $resolvedPk;
            self::assertPrimaryKeyUniqueForSchema($schema['name'], $resolvedPk, $rows);
        }

        // 4. Add indexes.
        foreach ($blueprint->indexes() as $index) {
            $indexKey = strtolower($index->name);
            if (isset($schema['indexes'][$indexKey])) {
                throw new SchemaException(sprintf(
                    'Index "%s" already exists on table "%s".',
                    $index->name,
                    $schema['name'],
                ));
            }

            $resolvedCols = self::resolveColumnReferences($schema['columns'], $index->columns, $schema['name'], sprintf('index "%s"', $index->name));
            $normalizedIndex = new IndexDefinition(
                name: $index->name,
                columns: $resolvedCols,
                unique: $index->unique,
            );

            if ($normalizedIndex->unique) {
                self::assertUniqueIndexForSchema($schema['name'], $normalizedIndex, $rows);
            }

            $schema['indexes'][$indexKey] = $normalizedIndex;
        }

        // 5. Add foreign keys.
        foreach ($blueprint->foreignKeys() as $foreignKey) {
            $fkKey = strtolower($foreignKey->name);
            if (isset($schema['foreignKeys'][$fkKey])) {
                throw new SchemaException(sprintf(
                    'Foreign key "%s" already exists on table "%s".',
                    $foreignKey->name,
                    $schema['name'],
                ));
            }

            $resolvedCols = self::resolveColumnReferences($schema['columns'], $foreignKey->columns, $schema['name'], sprintf('foreign key "%s"', $foreignKey->name));
            $schema['foreignKeys'][$fkKey] = new ForeignKeyDefinition(
                name: $foreignKey->name,
                columns: $resolvedCols,
                referencedTable: $foreignKey->referencedTable,
                referencedColumns: $foreignKey->referencedColumns,
                onDelete: $foreignKey->onDelete,
                onUpdate: $foreignKey->onUpdate,
            );
        }

        $this->tables[$key] = $schema;
        $this->rows[$key] = $rows;
    }

    public function dropTableIfExists(string $name): void
    {
        $key = strtolower($name);
        unset($this->tables[$key], $this->rows[$key]);
    }

    /**
     * @return TableSchema
     * @throws QueryException
     */
    public function requireTable(string $table): array
    {
        $key = strtolower($table);
        if (!isset($this->tables[$key])) {
            throw new QueryException(sprintf('Table "%s" does not exist.', $table));
        }

        return $this->tables[$key];
    }

    /**
     * Resolves a column name against the table schema (case-insensitive) and returns the canonical column name.
     *
     * @throws QueryException
     */
    public function requireColumn(string $table, string $column): string
    {
        $schema = $this->requireTable($table);
        $canonical = self::findColumnName($schema['columns'], $column);

        if ($canonical === null) {
            throw new QueryException(sprintf(
                'Column "%s" does not exist on table "%s".',
                $column,
                $schema['name'],
            ));
        }

        return $canonical;
    }

    /**
     * @return list<RowData>
     * @throws QueryException
     */
    public function rows(string $table): array
    {
        $key = strtolower($table);
        if (!isset($this->tables[$key])) {
            throw new QueryException(sprintf('Table "%s" does not exist.', $table));
        }

        return $this->rows[$key];
    }

    /**
     * @param array<string, string|int|float|bool|null> $values
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function insert(string $table, array $values): int
    {
        $key = strtolower($table);
        $schema = $this->requireTable($table);

        /** @var array<string, string|int|float|bool|null> $canonicalInput */
        $canonicalInput = [];
        foreach ($values as $column => $value) {
            $canonicalCol = $this->requireColumn($table, $column);
            $canonicalInput[$canonicalCol] = $value;
        }

        $nextAutoIncrement = $schema['nextAutoIncrement'];
        $assignedAutoId = null;

        /** @var RowData $row */
        $row = [];
        foreach ($schema['columns'] as $colName => $colDef) {
            if (array_key_exists($colName, $canonicalInput)) {
                $val = $canonicalInput[$colName];

                if ($val === null && !$colDef->nullable) {
                    throw new QueryException(sprintf(
                        'Column "%s" on table "%s" cannot be null.',
                        $colName,
                        $schema['name'],
                    ));
                }

                $coerced = self::coerceColumnValue($colDef, $val);
                if ($colDef->autoIncrement && is_int($coerced)) {
                    $assignedAutoId = $coerced;
                    if ($coerced >= $nextAutoIncrement) {
                        $nextAutoIncrement = $coerced + 1;
                    }
                }

                $row[$colName] = $coerced;
                continue;
            }

            if ($colDef->autoIncrement) {
                $assignedAutoId = $nextAutoIncrement;
                $nextAutoIncrement++;
                $row[$colName] = $assignedAutoId;
                continue;
            }

            if ($colDef->hasDefault) {
                $row[$colName] = self::coerceColumnValue($colDef, $colDef->default);
                continue;
            }

            if ($colDef->nullable) {
                $row[$colName] = null;
                continue;
            }

            throw new QueryException(sprintf(
                'Column "%s" on table "%s" has no default value and cannot be null.',
                $colName,
                $schema['name'],
            ));
        }

        $candidateRows = $this->rows[$key];
        $candidateRows[] = $row;

        self::assertRowConstraints($schema, $candidateRows);

        $rowId = $schema['nextRowId'];
        $schema['nextAutoIncrement'] = $nextAutoIncrement;
        $schema['nextRowId'] = $rowId + 1;

        $this->tables[$key] = $schema;
        $this->rows[$key] = $candidateRows;
        $this->lastInsertId = (string) ($assignedAutoId ?? $rowId);

        return 1;
    }

    /**
     * @param array<string, string|int|float|bool|null> $values
     * @param callable(RowData): bool $predicate
     * @throws QueryException
     * @throws UniqueConstraintViolationException
     */
    public function update(string $table, array $values, callable $predicate): int
    {
        $key = strtolower($table);
        $schema = $this->requireTable($table);

        /** @var array<string, string|int|float|bool|null> $canonicalUpdates */
        $canonicalUpdates = [];
        foreach ($values as $column => $value) {
            $canonicalCol = $this->requireColumn($table, $column);
            $colDef = $schema['columns'][$canonicalCol];

            if ($value === null && !$colDef->nullable) {
                throw new QueryException(sprintf(
                    'Column "%s" on table "%s" cannot be null.',
                    $canonicalCol,
                    $schema['name'],
                ));
            }

            $canonicalUpdates[$canonicalCol] = self::coerceColumnValue($colDef, $value);
        }

        $stagedRows = $this->rows[$key];
        $affected = 0;

        foreach ($stagedRows as $index => $row) {
            if (!$predicate($row)) {
                continue;
            }

            foreach ($canonicalUpdates as $colName => $newValue) {
                $row[$colName] = $newValue;
            }

            $stagedRows[$index] = $row;
            $affected++;
        }

        if ($affected === 0) {
            return 0;
        }

        self::assertRowConstraints($schema, $stagedRows);
        $this->rows[$key] = $stagedRows;

        return $affected;
    }

    /**
     * @param callable(RowData): bool $predicate
     * @throws QueryException
     */
    public function delete(string $table, callable $predicate): int
    {
        $key = strtolower($table);
        $this->requireTable($table);

        $remaining = [];
        $deleted = 0;

        foreach ($this->rows[$key] as $row) {
            if ($predicate($row)) {
                $deleted++;
            } else {
                $remaining[] = $row;
            }
        }

        $this->rows[$key] = $remaining;

        return $deleted;
    }

    /**
     * @param array<string, ColumnDefinition> $columns
     */
    private static function findColumnName(array $columns, string $name): ?string
    {
        if (isset($columns[$name])) {
            return $name;
        }

        foreach ($columns as $colName => $_def) {
            if (strcasecmp($colName, $name) === 0) {
                return $colName;
            }
        }

        return null;
    }

    /**
     * @param array<string, ColumnDefinition> $columns
     * @param list<string> $references
     * @return list<string>
     * @phpstan-return ($references is non-empty-list<string> ? non-empty-list<string> : list<string>)
     * @throws SchemaException
     */
    private static function resolveColumnReferences(
        array $columns,
        array $references,
        string $tableName,
        string $context,
    ): array {
        $resolved = [];
        foreach ($references as $ref) {
            $canonical = self::findColumnName($columns, $ref);
            if ($canonical === null) {
                throw new SchemaException(sprintf(
                    'Column "%s" referenced by %s does not exist on table "%s".',
                    $ref,
                    $context,
                    $tableName,
                ));
            }

            $resolved[] = $canonical;
        }

        return $resolved;
    }

    /**
     * @param TableSchema $schema
     * @param list<RowData> $rows
     * @throws UniqueConstraintViolationException
     */
    private static function assertRowConstraints(array $schema, array $rows): void
    {
        if ($schema['primaryKey'] !== []) {
            $seen = [];
            foreach ($rows as $row) {
                $key = self::encodeTuple($row, $schema['primaryKey'], false);
                if ($key !== null && isset($seen[$key])) {
                    throw new UniqueConstraintViolationException(sprintf(
                        'Primary key constraint violated on table "%s" (%s).',
                        $schema['name'],
                        implode(', ', $schema['primaryKey']),
                    ));
                }

                if ($key !== null) {
                    $seen[$key] = true;
                }
            }
        }

        foreach ($schema['indexes'] as $index) {
            if (!$index->unique) {
                continue;
            }

            $seen = [];
            foreach ($rows as $row) {
                $key = self::encodeTuple($row, $index->columns, true);
                if ($key === null) {
                    continue;
                }

                if (isset($seen[$key])) {
                    throw new UniqueConstraintViolationException(sprintf(
                        'Unique constraint "%s" violated on table "%s" (%s).',
                        $index->name,
                        $schema['name'],
                        implode(', ', $index->columns),
                    ));
                }

                $seen[$key] = true;
            }
        }
    }

    /**
     * @param list<string> $primaryKey
     * @param list<RowData> $rows
     * @throws SchemaException
     */
    private static function assertPrimaryKeyUniqueForSchema(string $tableName, array $primaryKey, array $rows): void
    {
        $seen = [];
        foreach ($rows as $row) {
            $key = self::encodeTuple($row, $primaryKey, false);
            if ($key !== null && isset($seen[$key])) {
                throw new SchemaException(sprintf(
                    'Cannot set primary key (%s) on table "%s": duplicate values exist.',
                    implode(', ', $primaryKey),
                    $tableName,
                ));
            }

            if ($key !== null) {
                $seen[$key] = true;
            }
        }
    }

    /**
     * @param list<RowData> $rows
     * @throws SchemaException
     */
    private static function assertUniqueIndexForSchema(string $tableName, IndexDefinition $index, array $rows): void
    {
        $seen = [];
        foreach ($rows as $row) {
            $key = self::encodeTuple($row, $index->columns, true);
            if ($key === null) {
                continue;
            }

            if (isset($seen[$key])) {
                throw new SchemaException(sprintf(
                    'Cannot add unique index "%s" on table "%s": duplicate values exist.',
                    $index->name,
                    $tableName,
                ));
            }

            $seen[$key] = true;
        }
    }

    /**
     * Encodes a tuple of column values for uniqueness checks.
     * When $nullsDistinct is true (SQL standard UNIQUE index), any NULL element yields null (no collision).
     *
     * @param RowData $row
     * @param list<string> $columns
     */
    private static function encodeTuple(array $row, array $columns, bool $nullsDistinct): ?string
    {
        $parts = [];

        foreach ($columns as $column) {
            $value = $row[$column] ?? null;

            if ($value === null) {
                if ($nullsDistinct) {
                    return null;
                }

                $parts[] = 'N';
                continue;
            }

            if (is_bool($value)) {
                $parts[] = 'I:' . ($value ? '1' : '0');
            } elseif (is_int($value)) {
                $parts[] = 'I:' . $value;
            } elseif (is_float($value)) {
                $parts[] = 'F:' . sprintf('%.17g', $value);
            } else {
                $parts[] = 'S:' . strlen($value) . ':' . $value;
            }
        }

        return implode('|', $parts);
    }

    private static function coerceColumnValue(ColumnDefinition $column, string|int|float|bool|null $value): string|int|float|bool|null
    {
        if ($value === null) {
            return null;
        }

        if ($column->type === ColumnType::Float && is_int($value)) {
            return (float) $value;
        }

        return $value;
    }
}
