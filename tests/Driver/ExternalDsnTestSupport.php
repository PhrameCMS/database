<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Driver;

use PhrameCms\Database\Driver\DbalConnection;
use PhrameCms\Database\Schema\IdentifierValidator;
use RuntimeException;

final class ExternalDsnTestSupport
{
    public const string ENV_VAR = 'PHRAME_TEST_DSN';

    public static function resolveDsn(): ?string
    {
        $raw = $_SERVER[self::ENV_VAR] ?? $_ENV[self::ENV_VAR] ?? getenv(self::ENV_VAR);

        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function expectedDriverName(string $dsn): string
    {
        $scheme = parse_url($dsn, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            $colonPos = strpos($dsn, ':');
            if ($colonPos !== false) {
                $scheme = substr($dsn, 0, $colonPos);
            }
        }

        if (!is_string($scheme) || $scheme === '') {
            throw new RuntimeException(sprintf(
                'Unable to determine database driver scheme from %s.',
                self::ENV_VAR,
            ));
        }

        return match (strtolower($scheme)) {
            'pgsql', 'postgres', 'postgresql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new RuntimeException(sprintf(
                'Unsupported %s driver scheme "%s". Expected pgsql, mysql, mariadb, or sqlite.',
                self::ENV_VAR,
                $scheme,
            )),
        };
    }

    public static function assertRequiredExtensionLoaded(string $driverName): void
    {
        $extension = match ($driverName) {
            'pgsql' => 'pdo_pgsql',
            'mysql' => 'pdo_mysql',
            'sqlite' => 'pdo_sqlite',
            default => throw new RuntimeException(sprintf('Unsupported driver "%s".', $driverName)),
        };

        if (!extension_loaded($extension)) {
            throw new RuntimeException(sprintf(
                '%s is set for driver "%s", but PHP extension "ext-%s" is not loaded.',
                self::ENV_VAR,
                $driverName,
                $extension,
            ));
        }
    }

    /**
     * Drops all user tables in the target database using a dedicated connection
     * so each test starts with a clean schema and a fresh session.
     */
    public static function resetDatabase(string $dsn): void
    {
        $cleanup = DbalConnection::fromDsn($dsn);
        $driver = $cleanup->driverName();

        if ($driver === 'pgsql') {
            $rows = $cleanup->select(
                'SELECT tablename AS table_name FROM pg_tables WHERE schemaname = current_schema()',
            );

            foreach ($rows as $row) {
                $table = $row['table_name'] ?? null;
                if (is_string($table) && IdentifierValidator::isValid($table)) {
                    $cleanup->execute(sprintf('DROP TABLE IF EXISTS "%s" CASCADE', $table));
                }
            }

            return;
        }

        if ($driver === 'mysql') {
            $rows = $cleanup->select(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
            );

            if ($rows === []) {
                return;
            }

            $cleanup->execute('SET FOREIGN_KEY_CHECKS = 0');

            try {
                foreach ($rows as $row) {
                    $table = $row['table_name'] ?? $row['TABLE_NAME'] ?? null;
                    if (is_string($table) && IdentifierValidator::isValid($table)) {
                        $cleanup->execute(sprintf('DROP TABLE IF EXISTS `%s`', $table));
                    }
                }
            } finally {
                $cleanup->execute('SET FOREIGN_KEY_CHECKS = 1');
            }

            return;
        }

        if ($driver === 'sqlite') {
            $rows = $cleanup->select(
                "SELECT name AS table_name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            );

            if ($rows === []) {
                return;
            }

            $cleanup->execute('PRAGMA foreign_keys = OFF');

            try {
                foreach ($rows as $row) {
                    $table = $row['table_name'] ?? null;
                    if (is_string($table) && IdentifierValidator::isValid($table)) {
                        $cleanup->execute(sprintf('DROP TABLE IF EXISTS "%s"', $table));
                    }
                }
            } finally {
                $cleanup->execute('PRAGMA foreign_keys = ON');
            }
        }
    }
}
