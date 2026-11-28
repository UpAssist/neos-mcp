<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Neos\Flow\Tests\FunctionalTestCase;

/**
 * Base class for functional tests that need Neos 9 content: sets up the content repository and the fixture of
 * ContentRepositoryFixture before every test. Requires a MySQL/MariaDB Testing database.
 */
abstract class ContentRepositoryTestCase extends FunctionalTestCase
{
    use ContentRepositoryFixture;

    protected static $testablePersistenceEnabled = true;

    protected $testableHttpEnabled = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContentFixture();
    }

    protected function tearDown(): void
    {
        $this->resetContentRuntimeState();
        parent::tearDown();
    }
}
