<?php

declare(strict_types=1);

namespace PhrameCms\Database\Contract;

use PhrameCms\Database\Exception\DatabaseException;

interface MigrationTrackerInterface
{
    /**
     * @throws DatabaseException
     */
    public function hasRun(string $module, string $version): bool;

    /**
     * @throws DatabaseException
     */
    public function markRun(string $module, string $version): void;

    /**
     * Returns all applied migration versions for a module in chronological order.
     *
     * @return list<string>
     * @throws DatabaseException
     */
    public function appliedVersions(string $module): array;
}
