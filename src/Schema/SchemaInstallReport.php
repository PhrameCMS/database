<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

final readonly class SchemaInstallReport
{
    /**
     * @param list<string> $installers Names of executed installers in execution order.
     * @param list<string> $tables Deduplicated list of tables across all installers, preserving order.
     * @param array<string, list<string>> $tablesByInstaller Per-installer table breakdown.
     */
    public function __construct(
        public array $installers,
        public array $tables,
        public array $tablesByInstaller,
    ) {}

    /**
     * @return array{
     *     installers: list<string>,
     *     tables: list<string>,
     *     tablesByInstaller: array<string, list<string>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'installers' => $this->installers,
            'tables' => $this->tables,
            'tablesByInstaller' => $this->tablesByInstaller,
        ];
    }
}
