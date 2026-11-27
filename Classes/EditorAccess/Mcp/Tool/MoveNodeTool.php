<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;

/**
 * MCP tool `neos_move_node` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class MoveNodeTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    public static function name(): string
    {
        return 'neos_move_node';
    }

    public static function description(): string
    {
        return 'Reorder or reparent a page or content node. Provide exactly one of insert_before, insert_after, or new_parent_id. Always writes to the mcp workspace.'
            . ' ' . self::WRITES_AI_WORKSPACE;
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'node_id' => [
                    'type' => 'string',
                    'description' => 'Node identifier to move — use nodeAggregateId (Neos 9) or contextPath (Neos 8)',
                ],
                'insert_before' => [
                    'type' => 'string',
                    'description' => 'Sibling node identifier — move to appear before this sibling',
                ],
                'insert_after' => [
                    'type' => 'string',
                    'description' => 'Sibling node identifier — move to appear after this sibling',
                ],
                'new_parent_id' => [
                    'type' => 'string',
                    'description' => 'New parent node identifier — move into this parent (as last child)',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used.',
                ],
            ],
            'required' => ['node_id'],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    public static function requiredScope(): string
    {
        return self::SCOPE_WRITE;
    }

    protected function run(array $arguments): array
    {
        return $this->contentWriteService->moveNode(
            $this->aiWorkspaceName(),
            self::string($arguments, 'node_id'),
            self::string($arguments, 'insert_before'),
            self::string($arguments, 'insert_after'),
            self::string($arguments, 'new_parent_id'),
            $this->dimensions($arguments)
        );
    }
}
