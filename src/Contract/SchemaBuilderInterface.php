<?php

declare(strict_types=1);

namespace PhrameCms\Database\Contract;

use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\TableBlueprint;

interface SchemaBuilderInterface
{
    /**
     * @param callable(TableBlueprint): void $callback
     * @throws SchemaException
     */
    public function createTable(string $name, callable $callback): void;

    /**
     * @param callable(TableBlueprint): void $callback
     * @throws SchemaException
     */
    public function alterTable(string $name, callable $callback): void;

    /**
     * @throws SchemaException
     */
    public function dropTableIfExists(string $name): void;

    /**
     * @throws SchemaException
     */
    public function hasTable(string $name): bool;

    /**
     * @throws SchemaException
     */
    public function hasColumn(string $table, string $column): bool;
}
