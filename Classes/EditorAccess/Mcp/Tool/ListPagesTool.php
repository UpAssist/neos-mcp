<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * MCP tool `neos_list_pages` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class ListPagesTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    public static function name(): string
    {
        return 'neos_list_pages';
    }

    public static function description(): string
    {
        return 'List all document nodes (pages) in the Neos CMS site as a flat tree with paths and titles. Neos 9: each page also lists its "references" (nodeAggregateIds of the referenced nodes).'
            . ' ' . self::READS_AI_WORKSPACE;
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'site' => [
                    'type' => 'string',
                    'description' => 'Site node name (see neos_list_sites). Defaults to the default site of the instance.',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used. Pages that only exist in another dimension and are shown through a fallback have "fallback": true.',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        return $this->contentReadService->listPages($this->aiWorkspaceName(), self::optionalString($arguments, 'site'), $this->dimensions($arguments));
    }
}
