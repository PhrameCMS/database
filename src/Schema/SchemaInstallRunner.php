<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Exception\DatabaseException;
use PhrameCms\Database\Exception\SchemaException;

final class SchemaInstallRunner
{
    /** @var list<array{name: string, installer: SchemaInstallerInterface}> */
    private readonly array $installers;

    /**
     * @param iterable<SchemaInstallerInterface> $installers
     * @throws SchemaException
     */
    public function __construct(iterable $installers = [])
    {
        $validated = [];
        /** @var array<string, true> $seen */
        $seen = [];

        foreach ($installers as $installer) {
            $name = trim($installer->name());

            if ($name === '') {
                throw new SchemaException('Schema installer name cannot be empty.');
            }

            if ($seen[$name] ?? false) {
                throw new SchemaException(sprintf(
                    'Duplicate schema installer name "%s".',
                    $name,
                ));
            }

            $seen[$name] = true;
            $validated[] = [
                'name' => $name,
                'installer' => $installer,
            ];
        }

        $this->installers = $validated;
    }

    /**
     * Invokes install() on each registered installer in deterministic discovery order.
     *
     * @throws DatabaseException
     */
    public function installAll(): SchemaInstallReport
    {
        $installerNames = [];
        $allTables = [];
        /** @var array<string, true> $seenTables */
        $seenTables = [];
        /** @var array<string, list<string>> $tablesByInstaller */
        $tablesByInstaller = [];

        foreach ($this->installers as $entry) {
            $name = $entry['name'];
            $installer = $entry['installer'];

            $installer->install();

            $installerNames[] = $name;
            $installerTables = $installer->tables();
            $tablesByInstaller[$name] = $installerTables;

            foreach ($installerTables as $table) {
                if (!($seenTables[$table] ?? false)) {
                    $seenTables[$table] = true;
                    $allTables[] = $table;
                }
            }
        }

        return new SchemaInstallReport(
            installers: $installerNames,
            tables: $allTables,
            tablesByInstaller: $tablesByInstaller,
        );
    }

    /**
     * Returns per-installer installation status in discovery order.
     *
     * @return array<string, array{name: string, installed: bool, tables: list<string>}>
     * @throws DatabaseException
     */
    public function status(): array
    {
        $statuses = [];

        foreach ($this->installers as $entry) {
            $name = $entry['name'];
            $installer = $entry['installer'];

            $statuses[$name] = [
                'name' => $name,
                'installed' => $installer->isInstalled(),
                'tables' => $installer->tables(),
            ];
        }

        return $statuses;
    }
}
