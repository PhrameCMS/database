<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Contract;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\MigrationTrackerInterface;
use PhrameCms\Database\Contract\QueryBuilderInterface;
use PhrameCms\Database\Contract\SchemaBuilderInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use SplFileInfo;

final class ContractsTest extends TestCase
{
    public function testAllPublicContractInterfacesExist(): void
    {
        foreach ([
            ConnectionInterface::class,
            QueryBuilderInterface::class,
            SchemaBuilderInterface::class,
            MigrationTrackerInterface::class,
            SchemaInstallerInterface::class,
        ] as $interface) {
            self::assertTrue(interface_exists($interface), $interface . ' should exist.');
        }
    }

    public function testConnectionInterfaceExposesRequiredMethods(): void
    {
        $reflection = new ReflectionClass(ConnectionInterface::class);

        $expectedMethods = [
            'driverName',
            'select',
            'execute',
            'lastInsertId',
            'beginTransaction',
            'commit',
            'rollback',
            'inTransaction',
            'transactional',
            'afterCommit',
            'query',
            'schema',
        ];

        $actualMethods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        );

        self::assertSame($expectedMethods, $actualMethods);
    }

    public function testQueryBuilderInterfaceExposesOnlyParameterizedMethods(): void
    {
        $reflection = new ReflectionClass(QueryBuilderInterface::class);

        $expectedMethods = [
            'table',
            'select',
            'where',
            'andWhere',
            'orWhere',
            'orderBy',
            'limit',
            'offset',
            'get',
            'first',
            'count',
            'insert',
            'update',
            'delete',
        ];

        $actualMethods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        );

        self::assertSame($expectedMethods, $actualMethods);

        foreach ($actualMethods as $methodName) {
            self::assertStringNotContainsStringIgnoringCase('raw', $methodName);
        }
    }

    public function testSchemaBuilderInterfaceExposesRequiredMethods(): void
    {
        $reflection = new ReflectionClass(SchemaBuilderInterface::class);

        $expectedMethods = [
            'createTable',
            'alterTable',
            'dropTableIfExists',
            'hasTable',
            'hasColumn',
        ];

        $actualMethods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        );

        self::assertSame($expectedMethods, $actualMethods);
    }

    public function testMigrationTrackerInterfaceExposesRequiredMethods(): void
    {
        $reflection = new ReflectionClass(MigrationTrackerInterface::class);

        $expectedMethods = [
            'hasRun',
            'markRun',
            'appliedVersions',
        ];

        $actualMethods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        );

        self::assertSame($expectedMethods, $actualMethods);
    }

    public function testSchemaInstallerInterfaceExposesRequiredMethodsAndServiceTag(): void
    {
        self::assertSame('phrame.schema_installer', SchemaInstallerInterface::SERVICE_TAG);

        $reflection = new ReflectionClass(SchemaInstallerInterface::class);

        $expectedMethods = [
            'name',
            'tables',
            'isInstalled',
            'install',
        ];

        $actualMethods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        );

        self::assertSame($expectedMethods, $actualMethods);
    }

    public function testZeroDoctrineTypesLeakInPublicNamespaces(): void
    {
        $root = dirname(__DIR__, 2);
        $publicDirs = [
            $root . '/src/Contract',
            $root . '/src/Schema',
            $root . '/src/Exception',
        ];

        $scannedFiles = 0;

        foreach ($publicDirs as $dir) {
            self::assertDirectoryExists($dir);

            /** @var RecursiveIteratorIterator<RecursiveDirectoryIterator> $iterator */
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $scannedFiles++;
                $contents = file_get_contents($file->getPathname());
                self::assertNotFalse($contents);
                self::assertStringNotContainsStringIgnoringCase(
                    'Doctrine\\',
                    $contents,
                    sprintf('Public file "%s" must not reference any Doctrine\\* type.', $file->getPathname()),
                );
            }
        }

        self::assertGreaterThan(0, $scannedFiles);

        foreach ([
            ConnectionInterface::class,
            QueryBuilderInterface::class,
            SchemaBuilderInterface::class,
            MigrationTrackerInterface::class,
            SchemaInstallerInterface::class,
        ] as $interface) {
            $reflection = new ReflectionClass($interface);

            foreach ($reflection->getMethods() as $method) {
                $returnType = $method->getReturnType();
                self::assertNotNull($returnType);
                $this->assertTypeHasNoDoctrineReference($returnType);

                foreach ($method->getParameters() as $parameter) {
                    $paramType = $parameter->getType();
                    self::assertNotNull($paramType);
                    $this->assertTypeHasNoDoctrineReference($paramType);
                }
            }
        }
    }

    private function assertTypeHasNoDoctrineReference(\ReflectionType $type): void
    {
        if ($type instanceof ReflectionNamedType) {
            self::assertStringNotContainsStringIgnoringCase('Doctrine\\', $type->getName());

            return;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $subType) {
                $this->assertTypeHasNoDoctrineReference($subType);
            }
        }
    }
}
