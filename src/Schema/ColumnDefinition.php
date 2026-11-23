<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

use PhrameCms\Database\Exception\SchemaException;

final readonly class ColumnDefinition
{
    public bool $hasDefault;

    /**
     * @throws SchemaException
     */
    public function __construct(
        public string $name,
        public ColumnType $type,
        public bool $nullable = false,
        public ?int $length = null,
        public string|int|float|bool|null $default = null,
        ?bool $hasDefault = null,
        public bool $autoIncrement = false,
        public bool $unsigned = false,
    ) {
        IdentifierValidator::assertValid($name, 'column');

        if ($length !== null && $length < 1) {
            throw new SchemaException(sprintf(
                'Column "%s" length must be a positive integer, got %d.',
                $name,
                $length,
            ));
        }

        if ($length !== null && $type !== ColumnType::String) {
            throw new SchemaException(sprintf(
                'Column "%s" of type "%s" does not support an explicit length.',
                $name,
                $type->value,
            ));
        }

        if ($autoIncrement && $type !== ColumnType::Integer && $type !== ColumnType::BigInt) {
            throw new SchemaException(sprintf(
                'Column "%s" of type "%s" cannot be auto-increment; only integer and bigint columns are supported.',
                $name,
                $type->value,
            ));
        }

        if ($autoIncrement && $nullable) {
            throw new SchemaException(sprintf(
                'Auto-increment column "%s" cannot be nullable.',
                $name,
            ));
        }

        if ($unsigned && $type !== ColumnType::Integer && $type !== ColumnType::BigInt && $type !== ColumnType::Float) {
            throw new SchemaException(sprintf(
                'Column "%s" of type "%s" cannot be unsigned; only numeric columns are supported.',
                $name,
                $type->value,
            ));
        }

        if ($hasDefault === false && $default !== null) {
            throw new SchemaException(sprintf(
                'Column "%s" cannot specify a non-null default value when hasDefault is false.',
                $name,
            ));
        }

        $resolvedHasDefault = $hasDefault ?? ($default !== null);

        if ($resolvedHasDefault && $default === null && !$nullable) {
            throw new SchemaException(sprintf(
                'Non-nullable column "%s" cannot have a null default value.',
                $name,
            ));
        }

        if ($default !== null) {
            self::assertDefaultTypeMatches($name, $type, $default);
        }

        $this->hasDefault = $resolvedHasDefault;
    }

    /**
     * @throws SchemaException
     */
    private static function assertDefaultTypeMatches(string $name, ColumnType $type, string|int|float|bool $default): void
    {
        $valid = match ($type) {
            ColumnType::String, ColumnType::Text, ColumnType::DateTime, ColumnType::Json => is_string($default),
            ColumnType::Integer, ColumnType::BigInt => is_int($default),
            ColumnType::Float => is_float($default) || is_int($default),
            ColumnType::Boolean => is_bool($default),
        };

        if (!$valid) {
            throw new SchemaException(sprintf(
                'Default value of type "%s" is incompatible with column "%s" of type "%s".',
                get_debug_type($default),
                $name,
                $type->value,
            ));
        }
    }
}
