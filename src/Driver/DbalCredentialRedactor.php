<?php

declare(strict_types=1);

namespace PhrameCms\Database\Driver;

/**
 * @internal Scrubs DSN URL passwords and key=value password parameters from database error messages.
 */
final class DbalCredentialRedactor
{
    private const string REDACTED_VALUE = '[REDACTED]';

    public static function redact(string $message): string
    {
        $scrubbed = preg_replace(
            '/\b([a-z][a-z0-9+._-]*:\/\/[^:@\/\s]*:)([^@\/\s]+)(@)/i',
            '$1' . self::REDACTED_VALUE . '$3',
            $message,
        ) ?? $message;

        return preg_replace(
            '/\b(password|passwd|pwd)(\s*=\s*)(?:\'[^\']*\'|"[^"]*"|[^\s;,\'"&]+)/i',
            '$1$2' . self::REDACTED_VALUE,
            $scrubbed,
        ) ?? $scrubbed;
    }
}
