<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

use PhrameCms\Database\Exception\SchemaException;

final readonly class IndexDefinition
{
    /** @var non-empty-list<string> */
    public array $columns;

    /**
     * @param non-empty-list<string> $columns
     * @throws SchemaException
     */
    public function __construct(
        public string $name,
        array $columns,
        public bool $unique = false,
    ) {
        IdentifierValidator::assertValid($name, 'index');

        if ($columns === []) {
            throw new SchemaException(sprintf('Index "%s" must include at least one column.', $name));
        }

        $seen = [];
        $normalized = [];

        foreach ($columns as $column) {
            IdentifierValidator::assertValid($column, 'column');
            $columnKey = strtolower($column);

            if (isset($seen[$columnKey])) {
                throw new SchemaException(sprintf(
                    'Index "%s" contains duplicate column "%s".',
                    $name,
                    $column,
                ));
            }

            $seen[$columnKey] = true;
            $normalized[] = $column;
        }

        $this->columns = $normalized;
    }
}
