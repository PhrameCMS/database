<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use PhrameCms\Database\Schema\ColumnType;
use PHPUnit\Framework\TestCase;

final class ColumnTypeTest extends TestCase
{
    public function testBackedEnumCasesAndValues(): void
    {
        $expected = [
            'String' => 'string',
            'Text' => 'text',
            'Integer' => 'integer',
            'BigInt' => 'bigint',
            'Float' => 'float',
            'Boolean' => 'boolean',
            'DateTime' => 'datetime',
            'Json' => 'json',
        ];

        $actual = [];
        foreach (ColumnType::cases() as $case) {
            $actual[$case->name] = $case->value;
        }

        self::assertSame($expected, $actual);
        self::assertSame(ColumnType::String, ColumnType::from('string'));
        self::assertSame(ColumnType::Json, ColumnType::from('json'));
        self::assertNull(ColumnType::tryFrom('varchar'));
    }
}
