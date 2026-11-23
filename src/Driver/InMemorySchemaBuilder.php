<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\IdentifierValidator;
use PhrameCms\Database\Schema\TableBlueprint;

final class InMemorySchemaBuilder implements SchemaBuilderInterface
{
    public function __construct(
        private readonly InMemoryStore $store,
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

        $this->store->createTable($blueprint);
    }

    /**
     * @param callable(TableBlueprint): void $callback
     * @throws SchemaException
     */
    public function alterTable(string $name, callable $callback): void
    {
        $blueprint = new TableBlueprint($name);
        $callback($blueprint);

        $this->store->alterTable($blueprint);
    }

    /**
     * @throws SchemaException
     */
    public function dropTableIfExists(string $name): void
    {
        IdentifierValidator::assertValid($name, 'table');

        $this->store->dropTableIfExists($name);
    }

    /**
     * @throws SchemaException
     */
    public function hasTable(string $name): bool
    {
        IdentifierValidator::assertValid($name, 'table');

        return $this->store->hasTable($name);
    }

    /**
     * @throws SchemaException
     */
    public function hasColumn(string $table, string $column): bool
    {
        IdentifierValidator::assertValid($table, 'table');
        IdentifierValidator::assertValid($column, 'column');

        return $this->store->hasColumn($table, $column);
    }
}
