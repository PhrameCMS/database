<?php

declare(strict_types=1);

namespace PhrameCms\Database\Tests\Schema;

use PhrameCms\Database\Exception\SchemaException;
use PhrameCms\Database\Schema\IdentifierValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdentifierValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validIdentifierProvider(): iterable
    {
        yield 'single lowercase letter' => ['a'];
        yield 'single uppercase letter' => ['Z'];
        yield 'leading underscore' => ['_internal_id'];
        yield 'snake case with digits' => ['phrame_migrations_v2'];
        yield 'mixed case' => ['UserProfile_1'];
        yield 'exact max length 63' => [str_repeat('a', IdentifierValidator::MAX_LENGTH)];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIdentifierProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'leading digit' => ['1users'];
        yield 'exceeds max length 64' => [str_repeat('a', IdentifierValidator::MAX_LENGTH + 1)];
        yield 'contains hyphen' => ['user-name'];
        yield 'contains dot' => ['users.id'];
        yield 'contains space' => ['user name'];
        yield 'sql injection semicolon' => ['users; DROP TABLE users;--'];
        yield 'double quotes' => ['"users"'];
        yield 'single quotes' => ["'users'"];
        yield 'backticks' => ['`users`'];
        yield 'trailing newline' => ["users\n"];
        yield 'leading newline' => ["\nusers"];
        yield 'null byte' => ["users\0"];
        yield 'non-ascii unicode' => ['bruger_æ'];
    }

    #[DataProvider('validIdentifierProvider')]
    public function testAcceptsValidIdentifiers(string $identifier): void
    {
        self::assertTrue(IdentifierValidator::isValid($identifier));
        IdentifierValidator::assertValid($identifier, 'table');
    }

    #[DataProvider('invalidIdentifierProvider')]
    public function testRejectsInvalidIdentifiers(string $identifier): void
    {
        self::assertFalse(IdentifierValidator::isValid($identifier));

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid column identifier');

        IdentifierValidator::assertValid($identifier, 'column');
    }

    public function testAssertValidUsesDefaultKindInMessage(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid identifier "bad-name". Identifiers must match [A-Za-z_][A-Za-z0-9_]* and be 1-63 characters.');

        IdentifierValidator::assertValid('bad-name');
    }

    public function testAssertValidTreatsEmptyKindAsDefaultIdentifierLabel(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('Invalid identifier "bad-name". Identifiers must match [A-Za-z_][A-Za-z0-9_]* and be 1-63 characters.');

        IdentifierValidator::assertValid('bad-name', '');
    }
}
