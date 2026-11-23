<?php

declare(strict_types=1);

namespace Phrame\Database\Tests;

use Composer\Autoload\ClassLoader;
use Doctrine\DBAL\Connection;
use Phrame\Core\Kernel;
use PHPUnit\Framework\TestCase;

final class BootstrapSmokeTest extends TestCase
{
    public function testPsr4AutoloadingIsConfigured(): void
    {
        self::assertTrue(class_exists(self::class));

        $vendorDir = realpath(dirname(__DIR__) . '/vendor');
        self::assertNotFalse($vendorDir);

        $loaders = ClassLoader::getRegisteredLoaders();
        self::assertArrayHasKey($vendorDir, $loaders);

        $prefixes = $loaders[$vendorDir]->getPrefixesPsr4();
        self::assertArrayHasKey('Phrame\\Database\\', $prefixes);
        self::assertArrayHasKey('Phrame\\Database\\Tests\\', $prefixes);

        $expectedSrc = realpath(dirname(__DIR__) . '/src');
        $expectedTests = realpath(dirname(__DIR__) . '/tests');
        self::assertNotFalse($expectedSrc);
        self::assertNotFalse($expectedTests);

        $srcPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['Phrame\\Database\\'],
        );
        $testsPaths = array_map(
            static fn(string $path): string|false => realpath($path),
            $prefixes['Phrame\\Database\\Tests\\'],
        );

        self::assertContains($expectedSrc, $srcPaths);
        self::assertContains($expectedTests, $testsPaths);
    }

    public function testCoreDependencyIsAutoloadable(): void
    {
        self::assertTrue(class_exists(Kernel::class));
    }

    public function testDoctrineDbalDependencyIsAutoloadable(): void
    {
        self::assertTrue(class_exists(Connection::class));
    }
}
