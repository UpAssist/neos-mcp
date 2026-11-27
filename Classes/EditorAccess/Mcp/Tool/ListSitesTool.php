<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * MCP tool `neos_list_sites` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class ListSitesTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    public static function name(): string
    {
        return 'neos_list_sites';
    }

    public static function description(): string
    {
        return 'List all sites of the Neos instance: name, node name, online state, domains and which one is the default site. Pass a site node name as "site" to neos_get_site_context, neos_list_pages, neos_list_pending_changes and neos_publish_changes to work on a site other than the default one.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->contentReadService->listSites();
    }
}
