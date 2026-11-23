<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnDefinition;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\ForeignKeyDefinition;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\IndexDefinition;
use PhrameCms\Database\Schema\TableBlueprint;

final class DbalSchemaBuilder implements SchemaBuilderInterface
{
    private const int DEFAULT_STRING_LENGTH = 255;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * @param callable(TableBlueprint): void $callback
     * @throws SchemaException
     */
    public function createTable(string $name, callable $callback): void
    {
        $blueprint = new TableBlueprint($name);
        $callback($blueprint);

        if ($blueprint->columns() === []) {
            throw new SchemaException(sprintf('Cannot create table "%s" without at least one column.', $name));
        }

        if ($blueprint->droppedColumns() !== []) {
            throw new SchemaException(sprintf('Cannot drop columns while creating table "%s".', $name));
        }

        try {
            $tableName = self::requireNonEmptyIdentifier($blueprint->tableName(), 'table');
            $editor = Table::editor()->setQuotedName($tableName);

            foreach ($blueprint->columns() as $columnDefinition) {
                $editor->addColumn(self::toDbalColumn($columnDefinition));
            }

            $primaryKeyColumns = $blueprint->primaryKeyColumns();
            if ($primaryKeyColumns !== []) {
                $editor->setPrimaryKeyConstraint(self::toDbalPrimaryKey($primaryKeyColumns));
            }

            foreach ($blueprint->indexes() as $indexDefinition) {
                $editor->addIndex(self::toDbalIndex($indexDefinition));
            }

            foreach ($blueprint->foreignKeys() as $foreignKeyDefinition) {
                $editor->addForeignKeyConstraint(self::toDbalForeignKey($foreignKeyDefinition));
            }

            $this->connection->createSchemaManager()->createTable($editor->create());
        } catch (DbalException $e) {
            throw new SchemaException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @param callable(TableBlueprint): void $callback
     * @throws SchemaException
     */
    public function alterTable(string $name, callable $callback): void
    {
        $blueprint = new TableBlueprint($name);
        $callback($blueprint);

        $tableName = self::requireNonEmptyIdentifier($blueprint->tableName(), 'table');

        try {
            $schemaManager = $this->connection->createSchemaManager();
            $fromTable = $schemaManager->introspectTableByQuotedName($tableName);
            $editor = $fromTable->edit();

            $droppedLookup = [];
            foreach ($blueprint->droppedColumns() as $droppedColumn) {
                $droppedLookup[strtolower($droppedColumn)] = true;
            }

            if ($droppedLookup !== []) {
                foreach ($fromTable->getIndexes() as $existingIndex) {
                    if ($existingIndex->isPrimary()) {
                        continue;
                    }

                    foreach ($existingIndex->getIndexedColumns() as $indexedColumn) {
                        $indexedColumnName = strtolower($indexedColumn->getColumnName()->getIdentifier()->getValue());
                        if (isset($droppedLookup[$indexedColumnName])) {
                            $editor->dropIndex($existingIndex->getObjectName());
                            break;
                        }
                    }
                }

                $remainingForeignKeys = [];
                $removedForeignKey = false;
                foreach ($fromTable->getForeignKeys() as $existingForeignKey) {
                    $referencesDroppedColumn = false;
                    foreach ($existingForeignKey->getReferencingColumnNames() as $referencingColumn) {
                        $referencingName = strtolower($referencingColumn->getIdentifier()->getValue());
                        if (isset($droppedLookup[$referencingName])) {
                            $referencesDroppedColumn = true;
                            $removedForeignKey = true;
                            break;
                        }
                    }

                    if (!$referencesDroppedColumn) {
                        $remainingForeignKeys[] = $existingForeignKey;
                    }
                }

                if ($removedForeignKey) {
                    $editor->setForeignKeyConstraints(...$remainingForeignKeys);
                }

                foreach ($blueprint->droppedColumns() as $droppedColumn) {
                    $editor->dropColumn(
                        UnqualifiedName::quoted(self::requireNonEmptyIdentifier($droppedColumn, 'column')),
                    );
                }
            }

            foreach ($blueprint->columns() as $columnDefinition) {
                $editor->addColumn(self::toDbalColumn($columnDefinition));
            }

            $primaryKeyColumns = $blueprint->primaryKeyColumns();
            if ($primaryKeyColumns !== []) {
                $editor->setPrimaryKeyConstraint(self::toDbalPrimaryKey($primaryKeyColumns));
            }

            foreach ($blueprint->indexes() as $indexDefinition) {
                $editor->addIndex(self::toDbalIndex($indexDefinition));
            }

            foreach ($blueprint->foreignKeys() as $foreignKeyDefinition) {
                $editor->addForeignKeyConstraint(self::toDbalForeignKey($foreignKeyDefinition));
            }

            $toTable = $editor->create();
            $diff = $schemaManager->createComparator()->compareTables($fromTable, $toTable);

            if (!$diff->isEmpty()) {
                $schemaManager->alterTable($diff);
            }
        } catch (DbalException $e) {
            throw new SchemaException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws SchemaException
     */
    public function dropTableIfExists(string $name): void
    {
        IdentifierValidator::assertValid($name, 'table');

        try {
            $schemaManager = $this->connection->createSchemaManager();
            $matchedTableName = self::findIntrospectedTableName($schemaManager, $name);

            if ($matchedTableName === null) {
                return;
            }

            $platform = $this->connection->getDatabasePlatform();
            $schemaManager->dropTable($matchedTableName->toSQL($platform));
        } catch (DbalException $e) {
            throw new SchemaException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws SchemaException
     */
    public function hasTable(string $name): bool
    {
        IdentifierValidator::assertValid($name, 'table');

        try {
            $schemaManager = $this->connection->createSchemaManager();

            return self::findIntrospectedTableName($schemaManager, $name) !== null;
        } catch (DbalException $e) {
            throw new SchemaException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @throws SchemaException
     */
    public function hasColumn(string $table, string $column): bool
    {
        $tableName = self::requireNonEmptyIdentifier($table, 'table');
        IdentifierValidator::assertValid($column, 'column');

        try {
            $columns = $this->connection->createSchemaManager()->introspectTableColumnsByQuotedName($tableName);
        } catch (DbalException $e) {
            throw new SchemaException($e->getMessage(), (int) $e->getCode(), $e);
        }

        foreach ($columns as $dbalColumn) {
            if (strcasecmp($dbalColumn->getObjectName()->getIdentifier()->getValue(), $column) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param AbstractSchemaManager<\Doctrine\DBAL\Platforms\AbstractPlatform> $schemaManager
     * @throws DbalException
     */
    private static function findIntrospectedTableName(
        AbstractSchemaManager $schemaManager,
        string $name,
    ): ?OptionallyQualifiedName {
        $caseInsensitiveMatch = null;

        foreach ($schemaManager->introspectTableNames() as $tableName) {
            $unqualified = $tableName->getUnqualifiedName()->getValue();

            if ($unqualified === $name) {
                return $tableName;
            }

            if ($caseInsensitiveMatch === null && strcasecmp($unqualified, $name) === 0) {
                $caseInsensitiveMatch = $tableName;
            }
        }

        return $caseInsensitiveMatch;
    }

    /**
     * @throws DbalException
     * @throws SchemaException
     */
    private static function toDbalColumn(ColumnDefinition $definition): Column
    {
        $columnName = self::requireNonEmptyIdentifier($definition->name, 'column');

        $typeName = match ($definition->type) {
            ColumnType::String => Types::STRING,
            ColumnType::Text => Types::TEXT,
            ColumnType::Integer => Types::INTEGER,
            ColumnType::BigInt => Types::BIGINT,
            ColumnType::Float => Types::FLOAT,
            ColumnType::Boolean => Types::BOOLEAN,
            ColumnType::DateTime => Types::DATETIME_IMMUTABLE,
            ColumnType::Json => Types::JSON,
        };

        $editor = Column::editor()
            ->setQuotedName($columnName)
            ->setTypeName($typeName)
            ->setNotNull(!$definition->nullable)
            ->setAutoincrement($definition->autoIncrement)
            ->setUnsigned($definition->unsigned);

        if ($definition->type === ColumnType::String) {
            $editor->setLength($definition->length ?? self::DEFAULT_STRING_LENGTH);
        }

        if ($definition->hasDefault) {
            $editor->setDefaultValue($definition->default);
        }

        return $editor->create();
    }

    /**
     * @param non-empty-list<string> $columns
     * @throws DbalException
     * @throws SchemaException
     */
    private static function toDbalPrimaryKey(array $columns): PrimaryKeyConstraint
    {
        $editor = PrimaryKeyConstraint::editor();

        foreach ($columns as $column) {
            $editor->addQuotedColumnName(self::requireNonEmptyIdentifier($column, 'column'));
        }

        return $editor->create();
    }

    /**
     * @throws DbalException
     * @throws SchemaException
     */
    private static function toDbalIndex(IndexDefinition $definition): Index
    {
        $editor = Index::editor()
            ->setQuotedName(self::requireNonEmptyIdentifier($definition->name, 'index'))
            ->setType($definition->unique ? IndexType::UNIQUE : IndexType::REGULAR);

        foreach ($definition->columns as $column) {
            $editor->addQuotedColumnName(self::requireNonEmptyIdentifier($column, 'column'));
        }

        return $editor->create();
    }

    /**
     * @throws DbalException
     * @throws SchemaException
     */
    private static function toDbalForeignKey(ForeignKeyDefinition $definition): ForeignKeyConstraint
    {
        $editor = ForeignKeyConstraint::editor()
            ->setQuotedName(self::requireNonEmptyIdentifier($definition->name, 'foreign key'))
            ->setQuotedReferencedTableName(
                self::requireNonEmptyIdentifier($definition->referencedTable, 'referenced table'),
            )
            ->setOnDeleteAction(ReferentialAction::from($definition->onDelete))
            ->setOnUpdateAction(ReferentialAction::from($definition->onUpdate));

        foreach ($definition->columns as $column) {
            $editor->addQuotedReferencingColumnName(self::requireNonEmptyIdentifier($column, 'column'));
        }

        foreach ($definition->referencedColumns as $column) {
            $editor->addQuotedReferencedColumnName(self::requireNonEmptyIdentifier($column, 'column'));
        }

        return $editor->create();
    }

    /**
     * @return non-empty-string
     * @throws SchemaException
     */
    private static function requireNonEmptyIdentifier(string $identifier, string $kind): string
    {
        IdentifierValidator::assertValid($identifier, $kind);
        assert($identifier !== '');

        return $identifier;
    }
}
