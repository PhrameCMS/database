<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\ColumnDefinition;
use PhrameCms\Database\Schema\ColumnType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColumnDefinitionTest extends TestCase
{
    public function testDefaultsWhenOnlyNameAndTypeProvided(): void
    {
        $column = new ColumnDefinition('title', ColumnType::String);

        self::assertSame('title', $column->name);
        self::assertSame(ColumnType::String, $column->type);
        self::assertFalse($column->nullable);
        self::assertNull($column->length);
        self::assertNull($column->default);
        self::assertFalse($column->hasDefault);
        self::assertFalse($column->autoIncrement);
        self::assertFalse($column->unsigned);
    }

    public function testExplicitStringLengthAndDefaults(): void
    {
        $minLength = new ColumnDefinition('code', ColumnType::String, length: 1, default: '');
        self::assertSame(1, $minLength->length);
        self::assertSame('', $minLength->default);
        self::assertTrue($minLength->hasDefault);

        $standard = new ColumnDefinition('email', ColumnType::String, nullable: false, length: 255, default: 'anon@example.test');
        self::assertSame(255, $standard->length);
        self::assertSame('anon@example.test', $standard->default);
        self::assertTrue($standard->hasDefault);
    }

    public function testNullableColumnWithAndWithoutExplicitNullDefault(): void
    {
        $noDefault = new ColumnDefinition('deleted_at', ColumnType::DateTime, nullable: true);
        self::assertTrue($noDefault->nullable);
        self::assertNull($noDefault->default);
        self::assertFalse($noDefault->hasDefault);

        $nullDefault = new ColumnDefinition('deleted_at', ColumnType::DateTime, nullable: true, default: null, hasDefault: true);
        self::assertTrue($nullDefault->nullable);
        self::assertNull($nullDefault->default);
        self::assertTrue($nullDefault->hasDefault);
    }

    public function testAutoIncrementAndUnsignedValidCombinations(): void
    {
        $intId = new ColumnDefinition('id', ColumnType::Integer, autoIncrement: true, unsigned: true);
        self::assertTrue($intId->autoIncrement);
        self::assertTrue($intId->unsigned);
        self::assertFalse($intId->nullable);

        $bigId = new ColumnDefinition('big_id', ColumnType::BigInt, autoIncrement: true, unsigned: true);
        self::assertTrue($bigId->autoIncrement);
        self::assertTrue($bigId->unsigned);

        $price = new ColumnDefinition('price', ColumnType::Float, default: 0, unsigned: true);
        self::assertTrue($price->unsigned);
        self::assertSame(0, $price->default);
        self::assertTrue($price->hasDefault);
    }

    /**
     * @return iterable<string, array{ColumnType, string|int|float|bool}>
     */
    public static function validDefaultByTypeProvider(): iterable
    {
        yield 'string' => [ColumnType::String, 'draft'];
        yield 'text' => [ColumnType::Text, ''];
        yield 'integer' => [ColumnType::Integer, 0];
        yield 'bigint' => [ColumnType::BigInt, 42];
        yield 'float with float' => [ColumnType::Float, 1.5];
        yield 'float with int' => [ColumnType::Float, 2];
        yield 'boolean false' => [ColumnType::Boolean, false];
        yield 'boolean true' => [ColumnType::Boolean, true];
        yield 'datetime' => [ColumnType::DateTime, '2026-01-01T00:00:00Z'];
        yield 'json' => [ColumnType::Json, '{}'];
    }

    #[DataProvider('validDefaultByTypeProvider')]
    public function testAcceptsMatchingDefaultValues(ColumnType $type, string|int|float|bool $default): void
    {
        $column = new ColumnDefinition('col', $type, default: $default);

        self::assertSame($default, $column->default);
        self::assertTrue($column->hasDefault);
    }

    /**
     * @return iterable<string, array{ColumnType, string|int|float|bool}>
     */
    public static function invalidDefaultByTypeProvider(): iterable
    {
        yield 'string with int' => [ColumnType::String, 123];
        yield 'text with bool' => [ColumnType::Text, true];
        yield 'integer with string' => [ColumnType::Integer, '123'];
        yield 'integer with float' => [ColumnType::Integer, 1.5];
        yield 'bigint with bool' => [ColumnType::BigInt, false];
        yield 'float with string' => [ColumnType::Float, '1.5'];
        yield 'float with bool' => [ColumnType::Float, true];
        yield 'boolean with int' => [ColumnType::Boolean, 1];
        yield 'datetime with int' => [ColumnType::DateTime, 123456];
        yield 'json with bool' => [ColumnType::Json, false];
    }

    #[DataProvider('invalidDefaultByTypeProvider')]
    public function testRejectsIncompatibleDefaultValueTypes(ColumnType $type, string|int|float|bool $default): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('is incompatible with column "col"');

        new ColumnDefinition('col', $type, default: $default);
    }

    public function testRejectsInvalidIdentifier(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid column identifier');

        new ColumnDefinition('bad column', ColumnType::String);
    }

    public function testRejectsZeroLength(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('length must be a positive integer, got 0');

        new ColumnDefinition('name', ColumnType::String, length: 0);
    }

    public function testRejectsNegativeLength(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('length must be a positive integer, got -10');

        new ColumnDefinition('name', ColumnType::String, length: -10);
    }

    /**
     * @return iterable<string, array{ColumnType}>
     */
    public static function nonStringColumnTypesProvider(): iterable
    {
        yield 'text' => [ColumnType::Text];
        yield 'integer' => [ColumnType::Integer];
        yield 'bigint' => [ColumnType::BigInt];
        yield 'float' => [ColumnType::Float];
        yield 'boolean' => [ColumnType::Boolean];
        yield 'datetime' => [ColumnType::DateTime];
        yield 'json' => [ColumnType::Json];
    }

    #[DataProvider('nonStringColumnTypesProvider')]
    public function testRejectsLengthOnNonStringTypes(ColumnType $type): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('does not support an explicit length');

        new ColumnDefinition('col', $type, length: 10);
    }

    /**
     * @return iterable<string, array{ColumnType}>
     */
    public static function nonAutoIncrementTypesProvider(): iterable
    {
        yield 'string' => [ColumnType::String];
        yield 'text' => [ColumnType::Text];
        yield 'float' => [ColumnType::Float];
        yield 'boolean' => [ColumnType::Boolean];
        yield 'datetime' => [ColumnType::DateTime];
        yield 'json' => [ColumnType::Json];
    }

    #[DataProvider('nonAutoIncrementTypesProvider')]
    public function testRejectsAutoIncrementOnNonIntegerTypes(ColumnType $type): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('cannot be auto-increment');

        new ColumnDefinition('col', $type, autoIncrement: true);
    }

    public function testRejectsNullableAutoIncrementColumn(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Auto-increment column "id" cannot be nullable');

        new ColumnDefinition('id', ColumnType::Integer, nullable: true, autoIncrement: true);
    }

    /**
     * @return iterable<string, array{ColumnType}>
     */
    public static function nonNumericTypesProvider(): iterable
    {
        yield 'string' => [ColumnType::String];
        yield 'text' => [ColumnType::Text];
        yield 'boolean' => [ColumnType::Boolean];
        yield 'datetime' => [ColumnType::DateTime];
        yield 'json' => [ColumnType::Json];
    }

    #[DataProvider('nonNumericTypesProvider')]
    public function testRejectsUnsignedOnNonNumericTypes(ColumnType $type): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('cannot be unsigned');

        new ColumnDefinition('col', $type, unsigned: true);
    }

    public function testRejectsHasDefaultFalseWithNonNullDefault(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('cannot specify a non-null default value when hasDefault is false');

        new ColumnDefinition('status', ColumnType::String, default: 'open', hasDefault: false);
    }

    public function testRejectsNullDefaultOnNonNullableColumn(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Non-nullable column "status" cannot have a null default value');

        new ColumnDefinition('status', ColumnType::String, nullable: false, default: null, hasDefault: true);
    }
}
