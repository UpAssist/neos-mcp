<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures;

use UpAssist\Neos\Mcp\EditorAccess\Mcp\EditorContext;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\AbstractEntityCrudTool;

/**
 * @internal test double for ToolBehaviourTest
 */
class ThrowingEntityCrudTestTool extends AbstractEntityCrudTool
{
    public function __construct(EditorContext $context, private readonly \Throwable $exception)
    {
        parent::__construct($context);
    }

    public static function name(): string
    {
        return 'test_entity_throwing';
    }

    public static function description(): string
    {
        return 'Throws.';
    }

    public static function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    protected function runEntityCrud(array $arguments): array
    {
        throw $this->exception;
    }
}
