<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use PhrameCms\Database\Schema\SchemaInstallReport;
use PHPUnit\Framework\TestCase;

final class SchemaInstallReportTest extends TestCase
{
    public function testExposesReadonlyPropertiesAndSerializesToArray(): void
    {
        $report = new SchemaInstallReport(
            installers: ['phrame.entity', 'acme.shop'],
            tables: ['phrame_entities', 'acme_orders', 'acme_line_items'],
            tablesByInstaller: [
                'phrame.entity' => ['phrame_entities'],
                'acme.shop' => ['acme_orders', 'acme_line_items'],
            ],
        );

        self::assertSame(['phrame.entity', 'acme.shop'], $report->installers);
        self::assertSame(['phrame_entities', 'acme_orders', 'acme_line_items'], $report->tables);
        self::assertSame([
            'phrame.entity' => ['phrame_entities'],
            'acme.shop' => ['acme_orders', 'acme_line_items'],
        ], $report->tablesByInstaller);

        self::assertSame([
            'installers' => ['phrame.entity', 'acme.shop'],
            'tables' => ['phrame_entities', 'acme_orders', 'acme_line_items'],
            'tablesByInstaller' => [
                'phrame.entity' => ['phrame_entities'],
                'acme.shop' => ['acme_orders', 'acme_line_items'],
            ],
        ], $report->toArray());
    }

    public function testEmptyReportSerializesCleanly(): void
    {
        $report = new SchemaInstallReport([], [], []);

        self::assertSame([
            'installers' => [],
            'tables' => [],
            'tablesByInstaller' => [],
        ], $report->toArray());
    }
}
