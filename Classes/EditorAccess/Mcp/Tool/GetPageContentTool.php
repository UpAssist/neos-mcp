<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * MCP tool `neos_get_page_content` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class GetPageContentTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    public static function name(): string
    {
        return 'neos_get_page_content';
    }

    public static function description(): string
    {
        return 'Get all content nodes on a specific page with their properties. Neos 9: each node also lists its "references" (nodeAggregateIds of the referenced nodes, in the format neos_update_node_property accepts). Call neos_get_site_context first if you have not already done so this session.'
            . ' ' . self::READS_AI_WORKSPACE;
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'node_id' => [
                    'type' => 'string',
                    'description' => 'Node identifier — use the nodeAggregateId (Neos 9) or path (Neos 8) from neos_get_site_context / neos_list_pages',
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

    protected function run(array $arguments): array
    {
        return $this->contentReadService->getPageContent($this->aiWorkspaceName(), self::string($arguments, 'node_id'), $this->dimensions($arguments));
    }
}
