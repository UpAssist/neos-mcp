<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures;

use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\GetSiteContextTool;

/**
 * @internal test double for ToolBehaviourTest: the site context of a site with a very large page tree
 */
class BigSiteContextTestTool extends GetSiteContextTool
{
    protected function run(array $arguments): array
    {
        return [
            'siteName' => 'Big',
            'nodeTypes' => [['name' => 'Some:Type', 'isContent' => true, 'isDocument' => false, 'properties' => ['title' => ['type' => 'string']]]],
            'pages' => array_fill(0, 5000, ['path' => '/sites/big/' . str_repeat('p', 40), 'title' => str_repeat('t', 40)]),
            'workflowInstructions' => 'kept',
        ];
    }
}
