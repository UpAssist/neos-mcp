<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures;

use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\AbstractTool;

/**
 * @internal test double for ToolBehaviourTest: changes a node without persisting, then fails
 */
class HalfWritingTestTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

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
        $context = $this->contextFactory->create(['workspaceName' => $this->aiWorkspaceName()]);
        $context->getNode('/sites/site-a/about')->setProperty('title', 'Half written');
        self::$changed = true;
        throw new \RuntimeException('failed after a change');
    }
}
