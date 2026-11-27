<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * MCP tool `neos_list_node_types` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class ListNodeTypesTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    public static function name(): string
    {
        return 'neos_list_node_types';
    }

    public static function description(): string
    {
        return 'List available content node types with their property schemas. Useful to know which types and properties are available before creating or updating nodes. Neos 9: references to other nodes (for example selected brands or a contact person) are listed separately under "references", each with "type" ("reference" for one node, "references" for several), "label" and "targetNodeTypes" (the node types that can be referenced, null if any node can). In Neos 8 references are regular properties of type "reference"/"references".';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'filter' => [
                    'type' => 'string',
                    'enum' => ['content', 'document', 'all'],
                    'default' => 'content',
                    'description' => '"content" for content elements, "document" for page types, "all" for everything',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->contentReadService->listNodeTypes(self::string($arguments, 'filter', 'content'));
    }
}
