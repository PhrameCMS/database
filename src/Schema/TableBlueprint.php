<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

use PhrameCms\Database\Exception\SchemaException;

final class TableBlueprint
{
    private string $tableName;

    /** @var array<string, ColumnDefinition> */
    private array $columns = [];

    /** @var list<string> */
    private array $primaryKey = [];

    /** @var array<string, true> */
    private array $primaryKeyLookup = [];

    /** @var array<string, IndexDefinition> */
    private array $indexes = [];

    /** @var array<string, ForeignKeyDefinition> */
    private array $foreignKeys = [];

    /** @var array<string, string> */
    private array $droppedColumns = [];

    /**
     * @throws SchemaException
     */
    public function __construct(string $tableName)
    {
        IdentifierValidator::assertValid($tableName, 'table');
        $this->tableName = $tableName;
    }

    public function tableName(): string
    {
        return $this->tableName;
    }

    /**
     * @throws SchemaException
     */
    public function column(
        string $name,
        ColumnType $type,
        bool $nullable = false,
        ?int $length = null,
        string|int|float|bool|null $default = null,
        ?bool $hasDefault = null,
        bool $autoIncrement = false,
        bool $unsigned = false,
    ): self {
        $definition = new ColumnDefinition(
            name: $name,
            type: $type,
            nullable: $nullable,
            length: $length,
            default: $default,
            hasDefault: $hasDefault,
            autoIncrement: $autoIncrement,
            unsigned: $unsigned,
        );

        $key = strtolower($name);

        if (isset($this->columns[$key])) {
            throw new SchemaException(sprintf(
                'Column "%s" is already defined on table "%s".',
                $name,
                $this->tableName,
            ));
        }

        if (isset($this->droppedColumns[$key])) {
            throw new SchemaException(sprintf(
                'Column "%s" cannot be both added and dropped in the same blueprint for table "%s".',
                $name,
                $this->tableName,
            ));
        }

        if ($nullable && isset($this->primaryKeyLookup[$key])) {
            throw new SchemaException(sprintf(
                'Primary key column "%s" on table "%s" cannot be nullable.',
                $name,
                $this->tableName,
            ));
        }

        $this->columns[$key] = $definition;

        return $this;
    }

    /**
     * @throws SchemaException
     */
    public function primaryKey(string ...$columns): self
    {
        if ($this->primaryKey !== []) {
            throw new SchemaException(sprintf(
                'Primary key is already defined on table "%s".',
                $this->tableName,
            ));
        }

        if ($columns === []) {
            throw new SchemaException(sprintf(
                'Primary key on table "%s" must include at least one column.',
                $this->tableName,
            ));
        }

        /** @var array<string, true> $seen */
        $seen = [];
        $normalized = [];

        foreach ($columns as $column) {
            IdentifierValidator::assertValid($column, 'column');
            $columnKey = strtolower($column);

            if (isset($seen[$columnKey])) {
                throw new SchemaException(sprintf(
                    'Primary key on table "%s" contains duplicate column "%s".',
                    $this->tableName,
                    $column,
                ));
            }

            if (isset($this->columns[$columnKey]) && $this->columns[$columnKey]->nullable) {
                throw new SchemaException(sprintf(
                    'Primary key column "%s" on table "%s" cannot be nullable.',
                    $column,
                    $this->tableName,
                ));
            }

            $seen[$columnKey] = true;
            $normalized[] = $column;
        }

        $this->primaryKey = $normalized;
        $this->primaryKeyLookup = $seen;

        return $this;
    }

    /**
     * @param non-empty-list<string> $columns
     * @throws SchemaException
     */
    public function uniqueIndex(array $columns, ?string $name = null): self
    {
        return $this->addIndex($columns, $name, true);
    }

    /**
     * @param non-empty-list<string> $columns
     * @throws SchemaException
     */
    public function index(array $columns, ?string $name = null): self
    {
        return $this->addIndex($columns, $name, false);
    }

    /**
     * @param non-empty-list<string> $columns
     * @param non-empty-list<string> $referencedColumns
     * @throws SchemaException
     */
    public function foreignKey(
        array $columns,
        string $referencedTable,
        array $referencedColumns,
        ?string $name = null,
        string $onDelete = 'RESTRICT',
        string $onUpdate = 'RESTRICT',
    ): self {
        if ($columns === []) {
            throw new SchemaException(sprintf(
                'Foreign key on table "%s" must include at least one local column.',
                $this->tableName,
            ));
        }

        foreach ($columns as $column) {
            IdentifierValidator::assertValid($column, 'column');
        }

        $resolvedName = $name ?? $this->generateIdentifierName('fk', $columns);
        $fkKey = strtolower($resolvedName);

        if (isset($this->foreignKeys[$fkKey])) {
            throw new SchemaException(sprintf(
                'Foreign key "%s" is already defined on table "%s".',
                $resolvedName,
                $this->tableName,
            ));
        }

        $this->foreignKeys[$fkKey] = new ForeignKeyDefinition(
            name: $resolvedName,
            columns: $columns,
            referencedTable: $referencedTable,
            referencedColumns: $referencedColumns,
            onDelete: $onDelete,
            onUpdate: $onUpdate,
        );

        return $this;
    }

    /**
     * @throws SchemaException
     */
    public function dropColumn(string $name): self
    {
        IdentifierValidator::assertValid($name, 'column');
        $key = strtolower($name);

        if (isset($this->columns[$key])) {
            throw new SchemaException(sprintf(
                'Column "%s" cannot be both added and dropped in the same blueprint for table "%s".',
                $name,
                $this->tableName,
            ));
        }

        if (isset($this->droppedColumns[$key])) {
            throw new SchemaException(sprintf(
                'Column "%s" is already marked to be dropped on table "%s".',
                $name,
                $this->tableName,
            ));
        }

        $this->droppedColumns[$key] = $name;

        return $this;
    }

    /**
     * @return list<ColumnDefinition>
     */
    public function columns(): array
    {
        return array_values($this->columns);
    }

    /**
     * @return list<string>
     */
    public function primaryKeyColumns(): array
    {
        return $this->primaryKey;
    }

    /**
     * @return list<IndexDefinition>
     */
    public function indexes(): array
    {
        return array_values($this->indexes);
    }

    /**
     * @return list<ForeignKeyDefinition>
     */
    public function foreignKeys(): array
    {
        return array_values($this->foreignKeys);
    }

    /**
     * @return list<string>
     */
    public function droppedColumns(): array
    {
        return array_values($this->droppedColumns);
    }

    /**
     * @param non-empty-list<string> $columns
     * @throws SchemaException
     */
    private function addIndex(array $columns, ?string $name, bool $unique): self
    {
        if ($columns === []) {
            throw new SchemaException(sprintf(
                'Index on table "%s" must include at least one column.',
                $this->tableName,
            ));
        }

        foreach ($columns as $column) {
            IdentifierValidator::assertValid($column, 'column');
        }

        $prefix = $unique ? 'uniq' : 'idx';
        $resolvedName = $name ?? $this->generateIdentifierName($prefix, $columns);
        $indexKey = strtolower($resolvedName);

        if (isset($this->indexes[$indexKey])) {
            throw new SchemaException(sprintf(
                'Index "%s" is already defined on table "%s".',
                $resolvedName,
                $this->tableName,
            ));
        }

        $this->indexes[$indexKey] = new IndexDefinition(
            name: $resolvedName,
            columns: $columns,
            unique: $unique,
        );

        return $this;
    }

    /**
     * @param non-empty-list<string> $columns
     */
    private function generateIdentifierName(string $prefix, array $columns): string
    {
        $candidate = sprintf('%s_%s_%s', $prefix, $this->tableName, implode('_', $columns));

        if (strlen($candidate) <= IdentifierValidator::MAX_LENGTH) {
            return $candidate;
        }

        $hash = substr(hash('sha256', $candidate), 0, 8);
        $maxPrefixLength = IdentifierValidator::MAX_LENGTH - 9;

        return substr($candidate, 0, $maxPrefixLength) . '_' . $hash;
    }
}
