<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Neos\Flow\Tests\FunctionalTestCase;

/**
 * Base class for functional tests that need Neos 9 content: sets up the content repository and the fixture of
 * ContentRepositoryFixture before every test. Requires a MySQL/MariaDB Testing database whose name contains "test"
 * (TestingDatabaseGuard): the test refuses to run, and does not tear down, on any other database.
 */
abstract class ContentRepositoryTestCase extends FunctionalTestCase
{
    use ContentRepositoryFixture;

    protected static $testablePersistenceEnabled = true;

    protected $testableHttpEnabled = true;

    private bool $databaseIsSafe = false;

    protected function setUp(): void
    {
        // Before parent::setUp(): PHPUnit runs tearDown() also after a failed setUp(), and Flow's tearDown() drops the database
        TestingDatabaseGuard::assertSafe();
        $this->databaseIsSafe = true;
        parent::setUp();
        $this->setUpContentFixture();
    }

    protected function tearDown(): void
    {
        if (!$this->databaseIsSafe) {
            return;
        }
        $this->resetContentRuntimeState();
        parent::tearDown();
    }
}
