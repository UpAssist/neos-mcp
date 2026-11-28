<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Flow\Core\Bootstrap;

/**
 * Flow's FunctionalTestCase::tearDown() drops every table of the configured database (SchemaTool::dropDatabase()).
 * The content tests only run when that database is clearly a test database: SQLite in memory, or a database whose
 * name contains "test". One wrong key in the Testing settings must never wipe a development database.
 */
final class TestingDatabaseGuard
{
    /**
     * @param array<string, mixed> $backendOptions Neos.Flow.persistence.backendOptions
     */
    public static function isSafe(array $backendOptions): bool
    {
        $driver = (string)($backendOptions['driver'] ?? '');
        if ($driver === 'pdo_sqlite') {
            return ($backendOptions['path'] ?? null) === ':memory:';
        }
        return preg_match('/test/i', (string)($backendOptions['dbname'] ?? '')) === 1;
    }

    /**
     * @param array<string, mixed>|null $backendOptions null: the settings of the running Flow application
     */
    public static function assertSafe(?array $backendOptions = null): void
    {
        $backendOptions ??= (array)Bootstrap::$staticObjectManager->get(ConfigurationManager::class)
            ->getConfiguration(ConfigurationManager::CONFIGURATION_TYPE_SETTINGS, 'Neos.Flow.persistence.backendOptions');
        if (!self::isSafe($backendOptions)) {
            throw new \RuntimeException(sprintf(
                'Refusing to run: the Testing database (driver "%s", dbname "%s") is not a test database. Flow drops all its tables after every functional test. Use pdo_sqlite with path ":memory:" or a dbname containing "test".',
                (string)($backendOptions['driver'] ?? ''),
                (string)($backendOptions['dbname'] ?? '')
            ), 1795000401);
        }
    }
}
