<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

use PhrameCms\Database\Exception\SchemaException;

final class IdentifierValidator
{
    public const int MAX_LENGTH = 63;

    private const string PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]{0,62}\z/';

    public static function isValid(string $identifier): bool
    {
        return preg_match(self::PATTERN, $identifier) === 1;
    }

    /**
     * @throws SchemaException
     */
    public static function assertValid(string $identifier, ?string $kind = null): void
    {
        if (!self::isValid($identifier)) {
            $label = ($kind !== null && $kind !== '') ? $kind . ' identifier' : 'identifier';

            throw new SchemaException(sprintf(
                'Invalid %s "%s". Identifiers must match [A-Za-z_][A-Za-z0-9_]* and be 1-%d characters.',
                $label,
                $identifier,
                self::MAX_LENGTH,
            ));
        }
    }
}
