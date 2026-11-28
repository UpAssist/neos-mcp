<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Command;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Command\McpCommandController;

class GenerateKeysTest extends UnitTestCase
{
    public function testWarnsForAKeyInsideAReleaseDirectory(): void
    {
        $warning = McpCommandController::releaseDirectoryWarning('/var/www/site/releases/42/Data/Persistent/UpAssist.Neos.Mcp/private.key');

        self::assertNotNull($warning);
        self::assertStringContainsString('release directory', $warning);
        self::assertStringContainsString('--path=', $warning);
        self::assertStringContainsString('inline', $warning);
    }

    public function testNoWarningForASharedDirectory(): void
    {
        self::assertNull(McpCommandController::releaseDirectoryWarning('/var/www/site/shared/Data/Persistent/UpAssist.Neos.Mcp/private.key'));
        self::assertNull(McpCommandController::releaseDirectoryWarning('/var/www/site/Data/Persistent/UpAssist.Neos.Mcp/private.key'));
    }
}
