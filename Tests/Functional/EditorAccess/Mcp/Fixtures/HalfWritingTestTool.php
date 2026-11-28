<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\AbstractTool;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\McpTestCase;

/**
 * @internal test double for ToolBehaviourTest: changes a node, then fails
 *
 * Neos 9 version of the Neos 8 double (which changed a node in the unit of work without persisting): the content
 * repository writes through commands, so the change is a command that already went through when the tool fails.
 */
class HalfWritingTestTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    public static bool $changed = false;

    public static function name(): string
    {
        return 'test_half_writing';
    }

    public static function description(): string
    {
        return 'Half writes.';
    }

    public static function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    protected function run(array $arguments): array
    {
        $this->contentWriteService->updateNodeProperty($this->aiWorkspaceName(), McpTestCase::ABOUT_ID, 'title', 'Half written');
        self::$changed = true;
        throw new \RuntimeException('failed after a change');
    }
}
