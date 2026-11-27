<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * MCP tool `neos_list_pending_changes` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class ListPendingChangesTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    public static function name(): string
    {
        return 'neos_list_pending_changes';
    }

    public static function description(): string
    {
        return 'List all content changes staged in the MCP workspace that have not yet been published to live. Call this before neos_publish_changes to review what will go live.'
            . ' ' . 'Editor access: lists the changes in your own private AI workspace; there is no "workspace" argument.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'site' => [
                    'type' => 'string',
                    'description' => 'Only list changes of this site (site node name, see neos_list_sites). Without it, changes of all sites are listed, each with its "site".',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used. Only list the changes made in these dimensions. Without it, the changes of all dimensions are listed, each with its "dimensions".',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        return $this->contentReadService->listPendingChanges($this->aiWorkspaceName(), self::optionalString($arguments, 'site'), $this->dimensions($arguments));
    }
}
