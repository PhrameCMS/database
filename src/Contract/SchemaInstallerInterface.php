<?php

declare(strict_types=1);

namespace PhrameCms\Database\Contract;

use PhrameCms\Database\Exception\DatabaseException;

interface SchemaInstallerInterface
{
    public const string SERVICE_TAG = 'phrame.schema_installer';

    /**
     * Unique installer identifier (e.g., "phrame.entity", "acme.shop").
     */
    public function name(): string;

    /**
     * Canonical table names managed by this installer.
     *
     * @return list<string>
     */
    public function tables(): array;

    /**
     * Returns true iff all tables managed by this installer exist.
     *
     * @throws DatabaseException
     */
    public function isInstalled(): bool;

    /**
     * Idempotently creates missing tables and indexes via SchemaBuilderInterface.
     *
     * @throws DatabaseException
     */
    public function install(): void;
}
