<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures;

use UpAssist\Neos\Mcp\EditorAccess\Mcp\EditorContext;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\AbstractTool;

/**
 * @internal test double for ToolBehaviourTest
 */
class BigTestTool extends AbstractTool
{
    public static function name(): string
    {
        return 'test_big';
    }

    public static function description(): string
    {
        return 'Big.';
    }

    public static function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    protected function run(array $arguments): array
    {
        return ['items' => array_fill(0, 20000, str_repeat('x', 20))];
    }
}
