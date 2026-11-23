<?php

declare(strict_types=1);

namespace PhrameCms\Database\Schema;

enum ColumnType: string
{
    case String = 'string';
    case Text = 'text';
    case Integer = 'integer';
    case BigInt = 'bigint';
    case Float = 'float';
    case Boolean = 'boolean';
    case DateTime = 'datetime';
    case Json = 'json';
}
