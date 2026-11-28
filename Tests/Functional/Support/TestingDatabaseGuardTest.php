<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Neos\Flow\Tests\FunctionalTestCase;

/**
 * No persistence: this test must not drop anything itself.
 */
class TestingDatabaseGuardTest extends FunctionalTestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function optionsProvider(): array
    {
        return [
            'mysql test db' => [['driver' => 'pdo_mysql', 'dbname' => 'flow_functional_testing', 'path' => ':memory:'], true],
            'mysql TEST db' => [['driver' => 'pdo_mysql', 'dbname' => 'NEOS_TEST'], true],
            'mysql dev db' => [['driver' => 'pdo_mysql', 'dbname' => 'neos', 'path' => ':memory:'], false],
            'mysql no dbname' => [['driver' => 'pdo_mysql'], false],
            'sqlite in memory' => [['driver' => 'pdo_sqlite', 'path' => ':memory:', 'dbname' => 'neos'], true],
            'sqlite file' => [['driver' => 'pdo_sqlite', 'path' => '/var/data/neos.sqlite', 'dbname' => 'flow_functional_testing'], false],
            'no driver' => [[], false],
        ];
    }

    /**
     * @test
     * @dataProvider optionsProvider
     * @param array<string, mixed> $options
     */
    public function decidesWhetherTheDatabaseMayBeDropped(array $options, bool $safe): void
    {
        self::assertSame($safe, TestingDatabaseGuard::isSafe($options));
        if (!$safe) {
            $this->expectExceptionCode(1795000401);
        }
        TestingDatabaseGuard::assertSafe($options);
    }

    /**
     * @test
     */
    public function theConfiguredTestingDatabaseIsSafe(): void
    {
        TestingDatabaseGuard::assertSafe();
        $this->addToAssertionCount(1);
    }
}
