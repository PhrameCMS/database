<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

use PhrameCms\Database\Exception\SchemaException;

final readonly class ForeignKeyDefinition
{
    /** @var list<string> */
    public const array ALLOWED_ACTIONS = [
        'RESTRICT',
        'CASCADE',
        'SET NULL',
        'NO ACTION',
    ];

    /** @var non-empty-list<string> */
    public array $columns;

    /** @var non-empty-list<string> */
    public array $referencedColumns;

    public string $onDelete;

    public string $onUpdate;

    /**
     * @param non-empty-list<string> $columns
     * @param non-empty-list<string> $referencedColumns
     * @throws SchemaException
     */
    public function __construct(
        public string $name,
        array $columns,
        public string $referencedTable,
        array $referencedColumns,
        string $onDelete = 'RESTRICT',
        string $onUpdate = 'RESTRICT',
    ) {
        IdentifierValidator::assertValid($name, 'foreign key');
        IdentifierValidator::assertValid($referencedTable, 'referenced table');

        $normalizedColumns = self::validateColumnList($name, $columns, 'local');
        $normalizedReferencedColumns = self::validateColumnList($name, $referencedColumns, 'referenced');

        if (count($normalizedColumns) !== count($normalizedReferencedColumns)) {
            throw new SchemaException(sprintf(
                'Foreign key "%s" must specify the same number of local (%d) and referenced (%d) columns.',
                $name,
                count($normalizedColumns),
                count($normalizedReferencedColumns),
            ));
        }

        $this->columns = $normalizedColumns;
        $this->referencedColumns = $normalizedReferencedColumns;
        $this->onDelete = self::normalizeAction($name, 'onDelete', $onDelete);
        $this->onUpdate = self::normalizeAction($name, 'onUpdate', $onUpdate);
    }

    /**
     * @param non-empty-list<string> $columns
     * @return non-empty-list<string>
     * @throws SchemaException
     */
    private static function validateColumnList(string $fkName, array $columns, string $role): array
    {
        if ($columns === []) {
            throw new SchemaException(sprintf(
                'Foreign key "%s" must include at least one %s column.',
                $fkName,
                $role,
            ));
        }

        $seen = [];
        $normalized = [];

        foreach ($columns as $column) {
            IdentifierValidator::assertValid($column, 'column');
            $columnKey = strtolower($column);

            if (isset($seen[$columnKey])) {
                throw new SchemaException(sprintf(
                    'Foreign key "%s" contains duplicate %s column "%s".',
                    $fkName,
                    $role,
                    $column,
                ));
            }

            $seen[$columnKey] = true;
            $normalized[] = $column;
        }

        return $normalized;
    }

    /**
     * @throws SchemaException
     */
    private static function normalizeAction(string $fkName, string $hook, string $action): string
    {
        $normalized = strtoupper(trim($action));

        if (!in_array($normalized, self::ALLOWED_ACTIONS, true)) {
            throw new SchemaException(sprintf(
                'Foreign key "%s" has invalid %s action "%s". Allowed actions: %s.',
                $fkName,
                $hook,
                $action,
                implode(', ', self::ALLOWED_ACTIONS),
            ));
        }

        return $normalized;
    }
}
